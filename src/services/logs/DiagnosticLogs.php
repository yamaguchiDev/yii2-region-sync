<?php

namespace yamaguchi\regionsync\services\logs;

/**
 * Bounded, read-only diagnostics based on Yamaguchi's Agent API.
 * Returns an explicit field allowlist, never raw messages, SQL, payloads or stack arguments.
 */
final class DiagnosticLogs
{
    private $sources;
    private $root;
    const WINDOW_BYTES = 131072;
    const FILTER_WINDOW_BYTES = 2097152;
    const JSON_MAX_BYTES = 1048576;

    public function __construct(array $sources, ?string $root = null)
    {
        $this->sources = $sources;
        $this->root = $root === null ? null : realpath($root);
        if ($root !== null && ($this->root === false || !is_dir($this->root))) {
            throw new \RuntimeException('Source directory unavailable.');
        }
    }

    public static function isName($value): bool
    {
        return is_string($value) && preg_match('/\A[a-zA-Z0-9_-][a-zA-Z0-9._-]{0,99}\z/', $value) === 1;
    }

    public static function isRoute($value): bool
    {
        return is_string($value) && strlen($value) <= 120
            && preg_match('~\A(?:/[a-zA-Z0-9_-]+)+\z~', $value) === 1;
    }

    public static function isId($value): bool
    {
        return is_string($value) && preg_match('/\A[1-9][0-9]{0,18}\z/', $value) === 1;
    }

    public static function isTrace($value): bool
    {
        return is_string($value) && preg_match('/\A[a-f0-9]{32}\z/', $value) === 1;
    }

    private function path(string $name)
    {
        if (!self::isName($name) || !isset($this->sources[$name]['path'])) {
            return null;
        }
        $path = $this->sources[$name]['path'];
        // Only explicitly configured individual files, never caller-supplied paths/globs.
        if (!is_string($path) || is_link($path) || !is_file($path) || !is_readable($path)) {
            return null;
        }
        $resolved = realpath($path);
        if ($resolved === false) {
            return null;
        }
        if ($this->root !== null) {
            $prefix = rtrim($this->root, '/\\') . DIRECTORY_SEPARATOR;
            $inside = DIRECTORY_SEPARATOR === '\\'
                ? strncasecmp($resolved, $prefix, strlen($prefix)) === 0
                : strpos($resolved, $prefix) === 0;
            if (!$inside) {
                return null;
            }
        }
        return $resolved;
    }

    public function catalog(): array
    {
        $result = [];
        foreach ($this->sources as $name => $source) {
            if (self::isName($name)) {
                $result[] = [
                    'file' => $name, 'topic' => $source['topic'] ?? $name,
                    'available' => $this->path($name) !== null,
                    'format' => $source['format'] ?? 'log',
                    'route_filter' => !empty($source['routeFilter']),
                ];
            }
        }
        return $result;
    }

    public function read(string $file, int $limit = 20, array $filter = []): array
    {
        if (($this->sources[$file]['format'] ?? 'log') !== 'json') {
            return $this->recent($file, $limit, $filter);
        }
        if ($filter) {
            throw new \InvalidArgumentException('Event filters are not supported for JSON reports.');
        }
        $path = $this->path($file);
        if ($path === null) {
            throw new \OutOfBoundsException('Report unavailable.');
        }
        $text = @file_get_contents($path, false, null, 0, self::JSON_MAX_BYTES + 1);
        if ($text === false) {
            throw new \RuntimeException('Cannot read report.');
        }
        if (strlen($text) > self::JSON_MAX_BYTES) {
            throw new \LengthException('Report exceeds byte limit.');
        }
        $document = json_decode($text, false, 32);
        if (json_last_error() !== JSON_ERROR_NONE || (!is_array($document) && !is_object($document))) {
            throw new \DomainException('Report must be a complete JSON object or array.');
        }
        return ['file' => $file, 'format' => 'json', 'document' => $document];
    }

    public function recent(string $file, int $limit = 20, array $filter = []): array
    {
        if ($limit < 1 || $limit > 100 || array_diff(array_keys($filter), ['route', 'id', 'trace_id', 'request_id'])) {
            throw new \InvalidArgumentException('Invalid filter or limit.');
        }
        $route = $filter['route'] ?? null;
        $id = $filter['id'] ?? null;
        if (($route !== null || $id !== null) && (!self::isRoute($route)
            || ($id !== null && !self::isId($id)) || empty($this->sources[$file]['routeFilter']))) {
            throw new \InvalidArgumentException('Route filtering is unavailable or invalid.');
        }
        foreach (['trace_id', 'request_id'] as $key) {
            if (isset($filter[$key]) && !self::isTrace($filter[$key])) {
                throw new \InvalidArgumentException('Invalid trace/request ID.');
            }
        }
        $path = $this->path($file);
        if ($path === null || !($stream = @fopen($path, 'rb'))) {
            throw new \OutOfBoundsException('Log source unavailable.');
        }
        $window = $filter ? self::FILTER_WINDOW_BYTES : self::WINDOW_BYTES;
        try {
            $stat = fstat($stream);
            if ($stat === false) {
                throw new \RuntimeException('Cannot read diagnostic journal.');
            }
            $start = max(0, $stat['size'] - $window);
            if (fseek($stream, max(0, $start - 1)) !== 0
                || ($start > 0 && ($previous = fgetc($stream)) === false)
                || ($text = fread($stream, $window)) === false) {
                throw new \RuntimeException('Cannot read diagnostic journal.');
            }
        } finally {
            fclose($stream);
        }
        $lines = explode("\n", $text);
        if ($start > 0 && $previous !== "\n") {
            array_shift($lines);
        }
        $events = [];
        $current = null;
        foreach ($lines as $line) {
            $json = substr($line, 0, 1) === '{' ? json_decode($line, true) : null;
            if (is_array($json) || preg_match('/^\[?(\d{4}-\d\d-\d\d[ T]\d\d:\d\d:\d\d)/', $line, $date)) {
                if ($current) {
                    $events[] = $current;
                }
                $current = [];
                if (is_array($json)) {
                    if (isset($json['time']) && is_string($json['time'])
                        && preg_match('/\A\d{4}-\d\d-\d\dT[0-9:+Z.-]+\z/', $json['time'])) {
                        $current['time'] = $json['time'];
                    }
                    foreach (['trace_id', 'request_id'] as $key) {
                        if (isset($json[$key]) && self::isTrace($json[$key])) {
                            $current[$key] = $json[$key];
                        }
                    }
                } else {
                    $current['time'] = $date[1];
                    if (preg_match('~\[request-route=((?:/[a-zA-Z0-9_-]+)+)(?:;id=([1-9][0-9]{0,18}))?\]~', $line, $m)) {
                        $current['request_route'] = $m[1];
                        if (isset($m[2])) {
                            $current['request_id_parameter'] = $m[2];
                        }
                    }
                    if (preg_match('/\[request-id=([a-f0-9]{32})\]/', $line, $m)) {
                        $current['request_id'] = $m[1];
                    }
                }
            }
            if ($current === null) {
                continue;
            }
            if (preg_match('/\[(error|warning|info|trace)\]\[([\w.\\\\:-]{1,120})\]/', $line, $m)) {
                $current['level'] = $m[1];
                $current['category'] = $m[2];
            }
            if (preg_match_all('~[\'"](event|stage|reason|route|status|operation)[\'"]\s*(?:=>|:)\s*[\'"]([a-zA-Z][\w./-]{0,95})[\'"]~', $line, $matches, PREG_SET_ORDER)) {
                foreach ($matches as $m) {
                    $current[$m[1]] = $m[2];
                }
            }
            if (preg_match('~Call to undefined method ([\w\\\\]+::\w+\(\))~', $line, $m)) {
                $current['undefined_method'] = $m[1];
            }
            // Known error patterns expose symbols, not arbitrary exception messages.
            if (preg_match('~Undefined (?:variable|index|array key):?\s+[\'"]?([a-zA-Z_][a-zA-Z0-9_]{0,100})~', $line, $m)) {
                $current['undefined_symbol'] = $m[1];
            }
            if (preg_match('~SQLSTATE\[([A-Z0-9]{5})\]~', $line, $m)) {
                $current['sqlstate'] = $m[1];
            }
            if (!isset($current['location']) && preg_match('~(?:^|[/\\\\])((?:themes|modules|common|components|commands|vendor/yamaguchi)[/\\\\][\w./\\\\-]+\.php)(?::|\()(\d+)~', $line, $m)) {
                $current['location'] = str_replace('\\', '/', $m[1]) . ':' . $m[2];
            }
        }
        if ($current) {
            $events[] = $current;
        }
        $events = array_filter($events, static function (array $event) use ($route, $id, $filter): bool {
            if ($route !== null && (($event['request_route'] ?? null) !== $route
                || ($id !== null && ($event['request_id_parameter'] ?? null) !== $id))) {
                return false;
            }
            foreach (['trace_id', 'request_id'] as $key) {
                if (isset($filter[$key]) && ($event[$key] ?? null) !== $filter[$key]) {
                    return false;
                }
            }
            return true;
        });
        return [
            'file' => $file, 'events' => array_slice(array_reverse($events), 0, $limit),
            'window_bytes' => strlen($text), 'truncated' => $start > 0,
            'filter' => $filter,
        ];
    }
}

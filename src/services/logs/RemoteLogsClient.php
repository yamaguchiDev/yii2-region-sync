<?php

namespace yamaguchi\regionsync\services\logs;

/** Standalone CLI client: no Yii bootstrap, database, redirects or token in URLs. */
final class RemoteLogsClient
{
    public static function validEndpoint($url): bool
    {
        if (!is_string($url) || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $parts = parse_url($url);
        return is_array($parts) && ($parts['scheme'] ?? '') === 'https' && !empty($parts['host'])
            && !isset($parts['user']) && !isset($parts['pass'])
            && !isset($parts['query']) && !isset($parts['fragment']);
    }

    public function query(array $config, array $parameters, callable $transport = null): array
    {
        $url = $config['endpoint'] ?? null;
        $token = $config['token'] ?? null;
        if (!self::validEndpoint($url) || !is_string($token)
            || !preg_match('/\Arlog_[a-f0-9]{64}\z/', $token)) {
            throw new \InvalidArgumentException('Configure endpoint and token in config/remote-logs-client.local.php.');
        }
        if (array_diff(array_keys($parameters), ['file', 'limit', 'route', 'id', 'trace_id', 'request_id'])) {
            throw new \InvalidArgumentException('Invalid parameters.');
        }
        if ($parameters) {
            $url .= '?' . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
        }
        $result = $transport === null ? $this->request($url, $token) : $transport($url, $token);
        $status = $result['status'] ?? 0;
        $body = $result['body'] ?? '';
        $data = json_decode($body, true);
        if ($status !== 200 || !is_array($data) || !isset($data['data']) || !is_array($data['data'])
            || !DiagnosticLogs::isTrace($data['request_id'] ?? null) || isset($data['data']['error'])) {
            $error = $data['data']['error'] ?? null;
            $known = ['disabled', 'method_not_allowed', 'https_required', 'unauthorized', 'invalid_parameters',
                'invalid_filter', 'source_unavailable', 'report_too_large', 'invalid_json_report', 'diagnostics_unavailable'];
            $reason = in_array($error, $known, true) ? ', ' . $error : '';
            throw new \RuntimeException('Remote logs API failed (HTTP ' . (int)$status . $reason . ').');
        }
        if (isset($parameters['file'])) {
            $filter = array_intersect_key($parameters, array_flip(['route', 'id', 'trace_id', 'request_id']));
            if (($data['data']['file'] ?? null) !== $parameters['file']) {
                throw new \RuntimeException('Remote logs API returned a different file.');
            }
            if (($data['data']['format'] ?? null) === 'json') {
                if ($filter || !is_array($data['data']['document'] ?? null)) {
                    throw new \RuntimeException('Remote logs API returned an invalid report or ignored a filter.');
                }
                // Preserve JSON objects even when they are empty or have numeric keys.
                $data['data']['document'] = json_decode($body)->data->document;
            } elseif (!is_array($data['data']['events'] ?? null) || ($data['data']['filter'] ?? null) !== $filter) {
                throw new \RuntimeException('Remote logs API returned a different file or filter.');
            }
        } elseif (!isset($data['data']['sources']) || !is_array($data['data']['sources'])) {
            throw new \RuntimeException('Remote logs API did not return a source catalog.');
        }
        return $data;
    }

    private function request(string $url, string $token): array
    {
        if (!extension_loaded('curl')) {
            throw new \RuntimeException('PHP cURL extension is required.');
        }
        $body = '';
        $handle = curl_init($url);
        try {
            curl_setopt_array($handle, [
                CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Accept: application/json'],
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_WRITEFUNCTION => static function ($handle, $chunk) use (&$body) {
                    if (strlen($body) + strlen($chunk) > 2097152) {
                        return 0;
                    }
                    $body .= $chunk;
                    return strlen($chunk);
                },
            ]);
            if (curl_exec($handle) === false) {
                throw new \RuntimeException('Remote logs transport error: cURL ' . curl_errno($handle)
                    . ' (' . curl_error($handle) . ').');
            }
            return ['status' => (int)curl_getinfo($handle, CURLINFO_HTTP_CODE), 'body' => $body];
        } finally {
            curl_close($handle);
        }
    }

    public static function createAccess(string $root, string $endpoint): array
    {
        if (!self::validEndpoint($endpoint) || !is_dir($root . '/config')) {
            throw new \InvalidArgumentException('Run from the application root and specify an HTTPS endpoint without query or credentials.');
        }
        $server = $root . '/config/remote-logs-access.local.php';
        $client = $root . '/config/remote-logs-client.local.php';
        if (file_exists($server) || file_exists($client) || is_link($server) || is_link($client)) {
            throw new \RuntimeException('Access files already exist; automatic replacement is forbidden.');
        }
        $token = 'rlog_' . bin2hex(random_bytes(32));
        $values = [
            $server => ['enabled' => true, 'tokenHashes' => [hash('sha256', $token)]],
            $client => ['endpoint' => $endpoint, 'token' => $token],
        ];
        $created = [];
        $mask = umask(0077);
        try {
            foreach ($values as $path => $value) {
                $handle = @fopen($path, 'x');
                if ($handle === false) {
                    throw new \RuntimeException('Cannot create access configuration.');
                }
                $created[] = $path;
                try {
                    $content = "<?php\n// Private deployment configuration. Do not commit.\nreturn " . var_export($value, true) . ";\n";
                    if (fwrite($handle, $content) !== strlen($content)) {
                        throw new \RuntimeException('Cannot write access configuration.');
                    }
                } finally {
                    fclose($handle);
                }
            }
        } catch (\Throwable $e) {
            foreach ($created as $path) {
                @unlink($path);
            }
            throw $e;
        } finally {
            umask($mask);
        }
        return ['server' => $server, 'client' => $client];
    }
}

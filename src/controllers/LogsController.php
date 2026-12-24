<?php

namespace yamaguchi\regionsync\controllers;

use Yii;
use yii\web\Controller;
use yii\web\Response;
use yamaguchi\regionsync\services\logs\DiagnosticLogs;

/** Stateless GET-only endpoint. No application user, cookie, session or donor token access. */
final class LogsController extends Controller
{
    // All non-GET requests are rejected explicitly, including POST without a CSRF token.
    public $enableCsrfValidation = false;

    public function actionIndex()
    {
        $response = Yii::$app->response;
        $response->format = Response::FORMAT_JSON;
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $requestId = bin2hex(random_bytes(16));
        $response->headers->set('X-Request-ID', $requestId);
        $reply = static function (int $status, array $data) use ($response, $requestId) {
            $response->statusCode = $status;
            return ['request_id' => $requestId, 'data' => $data];
        };
        $request = Yii::$app->request;
        $config = $this->module->remoteLogs;
        if (empty($config['enabled'])) {
            return $reply(404, ['error' => 'disabled']);
        }
        if ($request->method !== 'GET') {
            $response->headers->set('Allow', 'GET');
            return $reply(405, ['error' => 'method_not_allowed']);
        }
        if (!$request->isSecureConnection) {
            return $reply(403, ['error' => 'https_required']);
        }
        $header = $request->headers->get('Authorization', '');
        $valid = false;
        if (is_string($header) && preg_match('/\ABearer (rlog_[a-f0-9]{64})\z/', $header, $match)) {
            foreach (($config['tokenHashes'] ?? []) as $hash) {
                if (is_string($hash) && preg_match('/\A[a-f0-9]{64}\z/', $hash)
                    && hash_equals($hash, hash('sha256', $match[1]))) {
                    $valid = true;
                }
            }
        }
        if (!$valid) {
            $response->headers->set('WWW-Authenticate', 'Bearer realm="logs.read"');
            return $reply(401, ['error' => 'unauthorized']);
        }
        $query = $request->get();
        if (array_diff(array_keys($query), ['file', 'limit', 'route', 'id', 'trace_id', 'request_id'])) {
            return $reply(400, ['error' => 'invalid_parameters']);
        }
        $file = $query['file'] ?? null;
        $limit = $query['limit'] ?? '20';
        $filter = array_intersect_key($query, array_flip(['route', 'id', 'trace_id', 'request_id']));
        if (($file !== null && !DiagnosticLogs::isName($file)) || !is_string($limit)
            || !ctype_digit($limit) || (int)$limit < 1 || (int)$limit > 100
            || ($file === null && $filter)) {
            return $reply(400, ['error' => 'invalid_parameters']);
        }
        try {
            $sources = $config['sources'] ?? [];
            foreach ($sources as &$source) {
                $source['path'] = Yii::getAlias($source['path']);
            }
            unset($source);
            $root = isset($config['sourceRoot']) ? Yii::getAlias($config['sourceRoot']) : null;
            $logs = new DiagnosticLogs($sources, $root);
            return $reply(200, $file === null
                ? ['sources' => $logs->catalog()]
                : $logs->read($file, (int)$limit, $filter));
        } catch (\InvalidArgumentException $e) {
            return $reply(400, ['error' => 'invalid_filter']);
        } catch (\OutOfBoundsException $e) {
            return $reply(404, ['error' => 'source_unavailable']);
        } catch (\LengthException $e) {
            return $reply(413, ['error' => 'report_too_large']);
        } catch (\DomainException $e) {
            return $reply(422, ['error' => 'invalid_json_report']);
        } catch (\Throwable $e) {
            // Never reflect exception messages, configured paths or credentials.
            return $reply(503, ['error' => 'diagnostics_unavailable']);
        }
    }
}

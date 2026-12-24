<?php

namespace yamaguchi\regionsync\services\logs;

/** Optional FileTarget prefix; records only a route, numeric id and generated request ID. */
final class RequestContext
{
    private static $request;
    private static $requestId;

    public static function prefix($message): string
    {
        $prefix = '[-][-][-]';
        if (!(\Yii::$app instanceof \yii\web\Application)) {
            return $prefix;
        }
        $request = \Yii::$app->request;
        if (self::$request !== $request) {
            self::$request = $request;
            self::$requestId = bin2hex(random_bytes(16));
        }
        $route = '/' . ltrim($request->pathInfo, '/');
        if (DiagnosticLogs::isRoute($route)) {
            $id = $request->get('id');
            $prefix .= '[request-route=' . $route . (DiagnosticLogs::isId($id) ? ';id=' . $id : '') . ']';
        }
        return $prefix . '[request-id=' . self::$requestId . ']';
    }
}

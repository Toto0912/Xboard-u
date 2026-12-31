<?php

namespace App\Http\Middleware;

use App\Models\AdminAuditLog;
use Closure;

class RequestLog
{
    public function handle($request, Closure $next)
    {
        if ($request->method() !== 'POST') {
            return $next($request);
        }

        $response = $next($request);

        try {
            $admin = $request->user();
            if (!$admin || !$admin->is_admin) {
                return $response;
            }

            $action = $this->resolveAction($request->path());
            // Configuration and plugin payloads may contain arbitrary nested credentials.
            $data = ['fields' => array_keys($request->all())];
            $id = $request->input('id');
            if (str_starts_with($action, 'theme_appearance.')) {
                $data['fields'] = array_values(array_intersect($data['fields'], ['file', 'id', 'expected', 'confirmation', 'revision', 'settings']));
                if ($response->isSuccessful() && is_string($id) && preg_match('/\A[a-z0-9_-]{1,80}\z/', $id)) {
                    $data['id'] = $id;
                }
            } elseif (is_int($id) || (is_string($id) && ctype_digit($id))) {
                $data['id'] = (int) $id;
            }

            AdminAuditLog::insert([
                'admin_id' => $admin->id,
                'action' => $action,
                'method' => $request->method(),
                'uri' => $request->getPathInfo(),
                'request_data' => json_encode($data, JSON_UNESCAPED_UNICODE),
                'ip' => $request->getClientIp(),
                'created_at' => time(),
                'updated_at' => time(),
            ]);
        } catch (\Throwable $e) {
            \Log::warning('Audit log write failed', ['exception' => $e::class]);
        }

        return $response;
    }

    private function resolveAction(string $path): string
    {
        // api/v2/{secure_path}/user/update → user.update
        $path = preg_replace('#^api/v[12]/[^/]+/#', '', $path);
        // gift-card/create-template → gift_card.create_template
        $path = str_replace('-', '_', $path);
        // user/update → user.update, server/manage/sort → server_manage.sort
        $segments = explode('/', $path);
        $method = array_pop($segments);
        $resource = implode('_', $segments);

        return $resource . '.' . $method;
    }
}


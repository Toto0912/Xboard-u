<?php

namespace App\Http\Controllers\V2\Admin\Server;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\ServerRoute;
use App\Models\Server;
use App\Support\PanelDnsRoute;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class RouteController extends Controller
{
    public function fetch(Request $request)
    {
        $routes = ServerRoute::orderBy('id')->get();
        return [
            'data' => $routes
        ];
    }

    public function save(Request $request)
    {
        if ($request->input('action') === 'dns') throw new ApiException('旧 DNS 规则仅供查看或解除绑定。若原用途是按出站标签转发，请选择「代理出站 (Proxy)」；指定解析器请选择「指定 DNS 解析（仅 Singbox 内核有效）」。', 422);
        $params = $request->validate([
            'remarks' => 'required',
            'match' => 'required|array',
            'action' => 'required|in:block,direct,resolve,proxy',
            'action_value' => 'nullable'
        ], [
            'remarks.required' => '备注不能为空',
            'match.required' => '匹配值不能为空',
            'action.required' => '动作类型不能为空',
            'action.in' => '动作类型参数有误'
        ]);
        $params['match'] = array_values(array_filter($params['match']));
        if ($params['action'] === 'resolve') {
            if (!$params['match']) throw new ApiException('匹配值不能为空', 422);
            $params['action_value'] = PanelDnsRoute::validate($params['match'], $params['action_value'] ?? null);
            $id = $request->input('id');
            if ($id && ServerRoute::whereKey($id)->value('action') !== 'resolve') {
                foreach (Server::query()->where('enabled', true)->select(['id','name','route_ids','machine_id','type','protocol_settings','cdn_settings'])->cursor() as $node) {
                    if (in_array($id, $node->route_ids ?? [])) {
                        $proposed = new ServerRoute(['action' => 'resolve']);
                        $proposed->id = $id;
                        PanelDnsRoute::checkNode($node, [$proposed]);
                    }
                }
            }
        }
        // TODO: remove on 1.8.0
        if ($request->input('id')) {
            try {
                $route = ServerRoute::find($request->input('id'));
                if (!$route) {
                    throw new ApiException('路由不存在', 404);
                }
                $route->update($params);
                return $this->success(true);
            } catch (ApiException $e) {
                throw $e;
            } catch (\Exception $e) {
                Log::error($e);
                return $this->fail([500,'保存失败']);
            }
        }
        try{
            ServerRoute::create($params);
            return $this->success(true);
        }catch(\Exception $e){
            Log::error($e);
            return $this->fail([500,'创建失败']);
        }
    }

    public function drop(Request $request)
    {
        $route = ServerRoute::find($request->input('id'));
        if (!$route) throw new ApiException('路由不存在');
        $referenced = Server::query()->whereNotNull('route_ids')->get(['id', 'route_ids'])
            ->contains(fn ($server) => in_array((int) $route->id, array_map('intval', $server->route_ids ?? []), true));
        if ($referenced) {
            throw new ApiException('该路由已被节点所使用，无法删除', 400);
        }
        if (!$route->delete()) throw new ApiException('删除失败');
        return [
            'data' => true
        ];
    }
}

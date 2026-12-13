<?php

namespace App\Http\Controllers\V1\Admin\Server;

use App\Http\Controllers\Controller;
use App\Models\ServerRoute;
use App\Services\OxriftRouteComposition;
use App\Services\OxriftRoutingPolicy;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Yaml\Yaml;

class RouteController extends Controller
{
    public function fetch(Request $request)
    {
        $params = $request->validate(['id' => 'sometimes|required|integer']);
        if (isset($params['id'])) {
            $route = ServerRoute::findOrFail($params['id']);
            $record = $this->record($route);
            if ($route->format === ServerRoute::OXRIFT && $route->native_config !== null) {
                $record['native_config_yaml'] = $route->native_config_yaml ?? Yaml::dump(
                    $route->native_config,
                    10,
                    2,
                    Yaml::DUMP_OBJECT_AS_MAP | Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE
                );
            }
            return ['data' => $record];
        }

        $routes = ServerRoute::get();
        return [
            'data' => $routes->map(function (ServerRoute $route) {
                $record = $this->record($route);
                if ($route->format === ServerRoute::OXRIFT) {
                    $routingRules = $route->native_config->routing->rules ?? null;
                    $dnsRules = $route->native_config->dns->rules ?? null;
                    $default = $route->native_config->routing->default_outbound ?? null;
                    $record['match_count'] = (is_array($routingRules) ? count($routingRules) : 0)
                        + (is_array($dnsRules) ? count($dnsRules) : 0);
                    $record['default_outbound'] = is_string($default) ? $default : null;
                }
                unset($record['native_config'], $record['native_config_yaml']);
                return $record;
            }),
        ];
    }

    public function save(Request $request)
    {
        $params = $request->validate([
            'id' => 'sometimes|required|integer',
            'remarks' => 'required|string|max:255',
            'format' => 'sometimes|required|in:xray,oxrift-v1',
        ], ['remarks.required' => '备注不能为空']);
        $route = isset($params['id']) ? ServerRoute::findOrFail($params['id']) : new ServerRoute();
        unset($params['id']);
        $params['format'] = $params['format'] ?? $route->format ?? ServerRoute::XRAY;
        if ($params['format'] === ServerRoute::OXRIFT) {
            $nativeConfig = $this->nativeInput($request);
            $policy = OxriftRoutingPolicy::parse($nativeConfig);
            $params += [
                'native_config' => $policy,
                'native_config_yaml' => is_string($nativeConfig) ? $nativeConfig : null,
                'match' => '[]',
                'action' => '',
                'action_value' => null,
            ];
        } else {
            $params += $this->xray($request);
            $params['native_config'] = null;
            $params['native_config_yaml'] = null;
        }

        try {
            $route->fill($params);
            if ($route->exists && $route->format === ServerRoute::OXRIFT && $route->isDirty('native_config')) {
                OxriftRouteComposition::validateEdit($route);
            }
            if (!$route->save()) abort(500, '保存失败');
        } catch (QueryException $e) {
            // Do not report SQL bindings containing outbound credentials.
            abort(500, '保存失败');
        }
        return ['data' => true];
    }

    public function diagnose(Request $request): array
    {
        $policy = OxriftRoutingPolicy::parse($this->nativeInput($request));
        return ['data' => OxriftRoutingPolicy::diagnostics($policy)];
    }

    private function nativeInput(Request $request)
    {
        // Laravel's input bag decodes JSON maps and lists into the same PHP type.
        return $request->isJson()
            ? (json_decode($request->getContent())->native_config ?? null)
            : $request->input('native_config');
    }

    private function record(ServerRoute $route): array
    {
        $record = $route->toArray();
        if ($route->format === ServerRoute::OXRIFT) {
            $record['section'] = $route->native_config instanceof \stdClass
                ? OxriftRoutingPolicy::section($route->native_config)
                : 'complete';
        }
        $match = json_decode($route->match, true);
        if (is_array($match)) $record['match'] = $match;
        return $record;
    }

    private function xray(Request $request): array
    {
        $params = $request->validate([
            'match' => 'array|required_unless:action,default_out',
            'match.*' => 'string',
            'action' => 'required|in:block,block_ip,block_port,protocol,dns,route,route_ip,default_out',
            'action_value' => 'nullable|string',
        ], [
            'match.required_unless' => '匹配值不能为空',
            'action.required' => '动作类型不能为空',
            'action.in' => '动作类型参数有误',
        ]);
        if (in_array($params['action'], ['route', 'route_ip', 'default_out'], true)) {
            if (!is_object(json_decode($params['action_value'] ?? ''))) {
                throw ValidationException::withMessages(['action_value' => ['Xray 出站配置必须是有效的 JSON 对象']]);
            }
        }
        $params['match'] = json_encode($params['action'] === 'default_out'
            ? [] : array_values(array_filter($params['match'])));
        return $params;
    }

    public function drop(Request $request)
    {
        $route = ServerRoute::find($request->input('id'));
        if (!$route) abort(500, '路由不存在');
        if (!$route->delete()) abort(500, '删除失败');
        return [
            'data' => true
        ];
    }
}

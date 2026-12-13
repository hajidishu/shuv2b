<?php

namespace App\Services;

use App\Models\ServerRoute;
use App\Models\ServerV2node;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class OxriftRouteComposition
{
    private const MAPS = ['', 'outbounds', 'routing', 'dns', 'dns.nameserver', 'dns.hosts', 'geodata'];
    private const LISTS = ['routing.rules', 'dns.rules'];

    /** The input is keyed by strategy ID in the node's binding order. */
    public static function compose(array $policies): object
    {
        $merged = new \stdClass();
        $sources = [];
        foreach ($policies as $id => $policy) {
            self::merge($merged, $policy, '', $id, $sources);
        }
        if (!property_exists($merged, 'schema_version')) $merged->schema_version = 1;
        if (!property_exists($merged, 'outbounds')) $merged->outbounds = new \stdClass();
        if (!property_exists($merged, 'routing')) $merged->routing = new \stdClass();
        if ($merged->routing instanceof \stdClass && !property_exists($merged->routing, 'default_outbound')) {
            $merged->routing->default_outbound = 'direct';
        }
        if ($merged->outbounds instanceof \stdClass &&
            ($merged->routing->default_outbound ?? null) === 'direct' && !property_exists($merged->outbounds, 'direct')) {
            $merged->outbounds->direct = (object)['protocol' => 'direct'];
        }
        return $merged;
    }

    public static function validateBinding(array $ids): void
    {
        if (!$ids) return;
        $routes = ServerRoute::where('format', ServerRoute::OXRIFT)->whereIn('id', $ids)->get()->keyBy('id');
        try {
            self::fromRoutes($ids, $routes);
        } catch (InvalidArgumentException $error) {
            throw ValidationException::withMessages(['route_id' => [$error->getMessage()]]);
        }
    }

    public static function validateEdit(ServerRoute $candidate): void
    {
        $routes = null;
        foreach (ServerV2node::whereNotNull('route_id')->cursor() as $node) {
            $ids = array_unique(array_map('intval', $node->route_id ?? []));
            if (count($ids) < 2 || !in_array((int)$candidate->id, $ids, true)) continue;
            if ($routes === null) {
                $routes = ServerRoute::where('format', ServerRoute::OXRIFT)->get(['id', 'native_config'])->keyBy('id');
                $routes->put($candidate->id, $candidate);
            }
            try {
                self::fromRoutes($ids, $routes);
            } catch (InvalidArgumentException $error) {
                throw ValidationException::withMessages([
                    'native_config' => ['节点 #' . $node->id . ' 的配置无法合并。' . $error->getMessage()],
                ]);
            }
        }
    }

    public static function fromRoutes(array $ids, $routes): ?object
    {
        $policies = [];
        foreach ($ids as $id) {
            $route = $routes->get((int)$id);
            if ($route === null) continue;
            if (!$route->native_config instanceof \stdClass) {
                throw new InvalidArgumentException("Oxrift 策略 #{$route->id} 缺少配置。");
            }
            $policies[$route->id] = $route->native_config;
        }
        return $policies ? self::compose($policies) : null;
    }

    private static function merge(object $target, object $incoming, string $path, int $id, array &$sources): void
    {
        foreach ($incoming as $key => $value) {
            $field = $path === '' ? $key : $path . '.' . $key;
            $exists = property_exists($target, $key);
            if ($value instanceof \stdClass && in_array($field, self::MAPS, true) &&
                (!$exists || $target->{$key} instanceof \stdClass)) {
                if (!$exists) {
                    $target->{$key} = new \stdClass();
                    $sources[$field] = $id;
                }
                self::merge($target->{$key}, $value, $field, $id, $sources);
            } elseif (!$exists) {
                $target->{$key} = $value;
                $sources[$field] = $id;
            } elseif (in_array($field, self::LISTS, true) && is_array($target->{$key}) && is_array($value)) {
                $target->{$key} = array_merge($target->{$key}, $value);
            } elseif (self::canonical($target->{$key}) !== self::canonical($value)) {
                throw new InvalidArgumentException("Oxrift 策略 #{$sources[$field]} 与 #{$id} 的 {$field} 配置冲突。");
            }
        }
    }

    private static function canonical($value)
    {
        if ($value instanceof \stdClass) {
            $fields = get_object_vars($value);
            ksort($fields, SORT_STRING);
            // Preserve the distinction between a mapping and a sequence.
            return ['mapping', array_map([self::class, 'canonical'], $fields)];
        }
        if (is_array($value)) return ['sequence', array_map([self::class, 'canonical'], $value)];
        return $value;
    }
}

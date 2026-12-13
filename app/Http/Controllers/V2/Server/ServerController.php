<?php

namespace App\Http\Controllers\V2\Server;

use App\Http\Controllers\Controller;
use App\Models\ServerRoute;
use App\Services\ServerService;
use App\Services\V2nodeTransport;
use Illuminate\Http\Request;
use App\Utils\Helper;

class ServerController extends Controller
{
    private $nodeInfo;
    private $nodeId;
    private $serverService;

    public function __construct(Request $request)
    {
        $token = $request->input('token');

        // token 为空（业务失败，不抛异常）
        if (empty($token)) {
            response()->json([
                'status' => 'fail',
                'message' => 'token is null'
            ], 200)->send();
            exit;
        }

        // token 错误
        if ($token !== config('v2board.server_token')) {
            response()->json([
                'status' => 'fail',
                'message' => 'token is error'
            ], 200)->send();
            exit;
        }

        $this->nodeId = $request->input('node_id');
        $this->serverService = new ServerService();
        $this->nodeInfo = $this->serverService->getServer($this->nodeId, "v2node");

        // 节点不存在
        if (!$this->nodeInfo) {
            response()->json([
                'status' => 'fail',
                'message' => 'server is not exist'
            ], 200)->send();
            exit;
        }
    }

    // 后端获取配置
    public function config(Request $request)
    {
        $format = $request->input('routing_format', ServerRoute::XRAY);
        if (!in_array($format, [ServerRoute::XRAY, ServerRoute::OXRIFT], true)) {
            return response()->json(['message' => 'Supported routing formats: xray, oxrift-v1.'], 400);
        }
        $includeDns = $request->input('dns_format') === ServerRoute::OXRIFT;
        if ($format === ServerRoute::OXRIFT && $request->exists('dns_format') && !$includeDns) {
            return response()->json(['message' => 'Supported DNS format: oxrift-v1.'], 400);
        }
        if (V2nodeTransport::isMkcp($this->nodeInfo->network) &&
            $request->input('mkcp_format') !== V2nodeTransport::OXRIFT_FORMAT) {
            return response()->json(['message' => 'This mKCP node requires mkcp_format=oxrift-v1.'], 422);
        }

        $tlsSettings = $this->nodeInfo->tls_settings;
        if ($format === ServerRoute::XRAY) {
            // The original Go decoder expects these two fields as JSON strings.
            foreach (['reject_unknown_sni', 'xver'] as $field) {
                $value = $tlsSettings[$field] ?? null;
                if (is_scalar($value)) {
                    $tlsSettings[$field] = (string)(is_bool($value) ? (int)$value : $value);
                }
            }
        }

        $response = [
            'listen_ip' => $this->nodeInfo->listen_ip,
            'server_port' => $this->nodeInfo->server_port,
            'network' => $this->nodeInfo->network,
            'network_settings' => $this->nodeInfo->network_settings,
            'trusted_x_forwarded_for'=> $this->nodeInfo->trusted_x_forwarded_for,
            'protocol' => $this->nodeInfo->protocol,
            'tls' => $this->nodeInfo->tls,
            'tls_settings' => $tlsSettings,
            'encryption' => $this->nodeInfo->encryption,
            'encryption_settings' => $this->nodeInfo->encryption_settings,
            'flow' => $this->nodeInfo->flow,
            'cipher' => $this->nodeInfo->cipher,
            'congestion_control' => $this->nodeInfo->congestion_control,
            'zero_rtt_handshake' => $this->nodeInfo->zero_rtt_handshake ? true : false,
            'up_mbps' => $this->nodeInfo->up_mbps,
            'down_mbps' => $this->nodeInfo->down_mbps,
            'obfs' => $this->nodeInfo->obfs,
            'obfs_password' => $this->nodeInfo->obfs_password,
            'padding_scheme' => $this->nodeInfo->padding_scheme
        ];

        if ($format === ServerRoute::OXRIFT) {
            $response['trusted_proxies'] = $this->nodeInfo->trusted_proxies ?? [];
        }
        if ($this->nodeInfo->protocol === 'tuic') {
            $settings = $response['network_settings'];
            $response['network_settings'] = V2nodeTransport::withoutBrutal($settings);
            if ($request->input('tuic_format') === V2nodeTransport::OXRIFT_FORMAT &&
                isset($settings['brutal_mbps'])) {
                $response['oxrift_tuic'] = ['brutal_mbps' => $settings['brutal_mbps']];
            }
        }
        if ($this->nodeInfo->protocol === 'mieru') $response = array_merge($response, \App\Services\MieruSettings::nodeConfig($this->nodeInfo));
        if ($this->nodeInfo->protocol === 'naive') {
            $response['quic_congestion_control'] = $this->nodeInfo->congestion_control ?: 'bbr';
        }
        if ($this->nodeInfo->cipher === '2022-blake3-aes-128-gcm') {
            $response['server_key'] = Helper::getServerKey($this->nodeInfo->created_at, 16);
        }

        if ($this->nodeInfo->cipher === '2022-blake3-aes-256-gcm') {
            $response['server_key'] = Helper::getServerKey($this->nodeInfo->created_at, 32);
        }

        if ($this->nodeInfo->up_mbps == 0 && $this->nodeInfo->down_mbps == 0) {
            $response['ignore_client_bandwidth'] = true;
        } else {
            $response['ignore_client_bandwidth'] = false;
        }

        $response['base_config'] = [
            'push_interval' => (int)config('v2board.server_push_interval', 60),
            'pull_interval' => (int)config('v2board.server_pull_interval', 60),
            'node_report_min_traffic' => (int)config('v2board.server_node_report_min_traffic', 0),
            'device_online_min_traffic' => (int)config('v2board.server_device_online_min_traffic', 0)
        ];

        $response += $this->serverService->getRoutingConfig(
            $this->nodeId,
            $this->nodeInfo->route_id ?? [],
            $format,
            $includeDns
        );
        $result = response()->json($response);
        $eTag = sha1($result->getContent());
        $result->setEtag($eTag);
        // Older v2node versions send an unquoted tag.
        if ($request->header('If-None-Match') === $eTag) {
            $result->setNotModified();
        } else {
            $result->isNotModified($request);
        }

        return $result;
    }
}

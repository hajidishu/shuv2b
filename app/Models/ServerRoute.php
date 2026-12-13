<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ServerRoute extends Model
{
    public const XRAY = 'xray';
    public const OXRIFT = 'oxrift-v1';

    protected $table = 'v2_server_route';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    protected $casts = [
        'native_config' => 'object',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
    ];
}

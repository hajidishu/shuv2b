<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\TrimStrings as Middleware;

class TrimStrings extends Middleware
{
    /**
     * The names of the attributes that should not be trimmed.
     *
     * @var array
     */
    protected $except = [
        'password',
        'password_confirmation',
        'native_config',
        'network_settings.seed',
        'changes.network_settings.seed',
    ];

    protected function transform($key, $value)
    {
        if (strpos($key, 'native_config.outbounds.') === 0) return $value;
        if (preg_match('/^(?:changes\.)?trusted_x_forwarded_for\./', $key)) return $value;
        return parent::transform($key, $value);
    }
}

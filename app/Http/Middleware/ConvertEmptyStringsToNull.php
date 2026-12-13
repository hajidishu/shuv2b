<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull as Middleware;

class ConvertEmptyStringsToNull extends Middleware
{
    protected function transform($key, $value)
    {
        // Oxrift distinguishes an explicit null from a supplied local resource path.
        if (strpos($key, 'native_config.outbounds.') === 0) return $value;
        return parent::transform($key, $value);
    }
}

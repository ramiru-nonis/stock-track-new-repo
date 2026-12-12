<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

abstract class Controller
{
    /** Largest page a client may ask for, so `?per_page=1000000` cannot dump a whole table. */
    protected const MAX_PER_PAGE = 100;

    protected function perPage(Request $request, int $default = 15): int
    {
        return max(1, min($request->integer('per_page', $default), self::MAX_PER_PAGE));
    }
}

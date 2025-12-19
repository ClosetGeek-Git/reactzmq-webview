<?php

namespace Closetgeek\Stemdj;

class WebviewFactory
{
    public static function create() {
        $webviewBase = self::construct();

        WebviewSingleton::set($webviewBase);

        return $webviewBase;
    }

    private static function construct() {
        return new WebviewBase(true);
    }
}

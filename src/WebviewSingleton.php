<?php

namespace Closetgeek\Stemdj;

class WebviewSingleton
{
    private static $instance;
    private static $closed = false;

    public static function get()
    {
        if (self::$instance instanceof WebviewBase) {
            return self::$instance;
        }

        self::$instance = $loop = WebviewFactory::create();
        $closed =& self::$closed;

        return self::$instance;
    }

    public static function set(WebviewBase $webviewBase)
    {
        self::$instance = $webviewBase;
    }

    public static function addWebview(object $webview)
    {
        if (self::$instance === null) {
            self::get();
        }

        self::$instance->add_webview($webview);
    }

    public static function removeWebview(int|object $webview)
    {
        if (self::$instance === null) {
            self::get();
        }

        self::$instance->remove_webview($webview);
    }

    public static function bindObject(int $webview_objid, object $obj) 
    {
        if (self::$instance === null) {
            self::get();
        }

        self::$instance->bind_object($webview_objid, $obj);
    }

    public static function unbindObject(int $objid) 
    {
        if (self::$instance === null) {
            self::get();
        }

        self::$instance->unbind_object($objid);
    }

    public static function on($cb_name, $moduleObject, $cb)
    {
        if (self::$instance === null) {
            self::get();
        }

        self::$instance->on($cb_name, $moduleObject, $cb);
    }    

    public static function close()
    {
        self::$closed = true;
        if (self::$instance !== null) {
            self::$instance->close();
        }
    }

    public static function reset()
    {
        if (self::$instance !== null) {
            self::$instance = null;
        }
    }    
}

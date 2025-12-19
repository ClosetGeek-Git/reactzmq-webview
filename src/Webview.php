<?php

namespace Closetgeek\Stemdj;

use React\EventLoop\Loop;

use Closetgeek\Stemdj\JsMirror;

class Webview
{
    public $webviewBase = null;

    public $flags = 0;

    public $objid = null;
    public $wvobjid = null;
    public $_vdjwebview = null;

    public $boundObjects_id_ref = [];

    public $js_event_obj_names = [];
    public $js_event_method_names = [];

    public $zmq_requestor = null;
    public $vdj = null;

    function __construct($vdj, $title, $path /*, $name, ... $args*/)
    {
        $this->vdj = $vdj;

        $this->webviewBase = WebviewSingleton::get();

        $this->objid = spl_object_id($this);

        $this->_vdjwebview = new \Webview\WebView();
        
        
        $this->wvobjid = spl_object_id($this->_vdjwebview);

        echo "obj_id: ".$this->wvobjid."\n";
        
        if(isset($GLOBALS['_VDJCONF']))
        {
            $json_config = json_encode($GLOBALS['_VDJCONF']);
            var_dump($json_config);
            $this->_vdjwebview->OpenWindow($path, $title, $json_config);
        
        }else
        {
            $this->_vdjwebview->OpenWindow($path, $title);
        }        

        $this->_vdjwebview->send("window.objid = ".$this->objid.";");

        $this->webviewBase->add_webview($this);

        $zmq_context = \ZMQContext::acquire();

        $this->zmq_requestor = new \ZMQSocket($zmq_context, \ZMQ::SOCKET_ROUTER);
        $this->zmq_requestor->setSockOpt (\ZMQ::SOCKOPT_IDENTITY, (string)$this->wvobjid);
        $this->zmq_requestor->connect("inproc:///tmp/reqthread");         

        Loop::addReadStream($this->zmq_requestor, function ($zmq_requestor)
        {
            $message = $zmq_requestor->recvMulti();

            if(count($message) <= 2)
            {
                //error
            }

            $event = json_decode(trim($message[2]));

            if(isset($event->result)) {
                $command = sprintf('window.req_promises[%d].resolve(%s)', $event->seq, json_encode((object)$message[2]));
            }else {
                $command = sprintf('window.req_promises[%d].reject(%s)', $event->seq, json_encode((object)$message[2]));
            }

            $this->_vdjwebview->send($command);
        });

    }

    function setSize(int $width, int $height)
    {
        $this->_vdjwebview->setSize($width, $height);
    }   

    function fullscreen(bool $is_fulscreen)
    {
        $this->_vdjwebview->fullscreen($is_fulscreen);
    }   
 
    function set_event_method(string|int $id, string $obj_name, $method_name)
    {
        $this->js_event_obj_names[$id] = $obj_name;
        $this->js_event_method_names[$id] = $method_name;
    }

    function emit(string|int $id, string $event, array $args)
    {   
        $args = [$event, $args];
        $json_args = json_encode($args); // 
        $ev_call = "{$id}.{$this->js_event_obj_names[$id]}.{$this->js_event_method_names[$id]}.apply({$id}.{$this->js_event_obj_names[$id]}, JSON.parse('{$json_args}'));";
        $this->send($ev_call);
    }

    function bind_object(string|int $id, object $obj)
    {
        $ref = JsMirror::wv_reflect($obj);

        $this->webviewBase->bind_object($this->objid, $obj);
        $this->boundObjects_id_ref[$id] = spl_object_id($obj);
        
        $js = JsMirror::create_js_mirror($id, $ref);

        $this->send($js);
    }

    function unbind_object(string|int $id)
    {   
       if(isset($this->boundObjects_id_ref[$id]))
        {
            $objid = $this->boundObjects_id_ref[$id];
            $this->webviewBase->unbind_object($objid);
            
            $this->events[$objid]->removeAllListeners();

            unset($this->boundObjects_id_ref[$id]);
            unset($this->js_event_obj_names[$id]);
            unset($this->js_event_method_names[$id]);
            
        }

        $this->send("delete ".$id.";");
    }    

    function send(string $jscommand)
    {
        $this->_vdjwebview->send($jscommand);
    }

    function post_message(string $jscommand)
    {
        $this->_vdjwebview->post_message($jscommand);
    }    

    // will be used for javascript eventing into PHP via JSON-RPC notices
    function on(string|int $id, string $event_name, callable $cb)
    {
        if(isset($this->boundObjects_id_ref[$id]))
        {
            $objid = $this->boundObjects_id_ref[$id];
            $this->webviewBase->on($objid, $event_name, $cb);
        }     
    }

    function close()
    {

        if($this->zmq_requestor != null)
        {
            Loop::removeReadStream($this->zmq_requestor);
            $this->zmq_requestor->disconnect("inproc:///tmp/reqthread");
        }

        unset($this->zmq_requestor);

        if($this->_vdjwebview != null)
        {
            $this->_vdjwebview->destroyWindow();
            $this->_vdjwebview->destruct();
        
            $this->_vdjwebview = null;

            $this->webviewBase->remove_webview($this->objid);
        }

        WebviewSingleton::reset();
    }    
};

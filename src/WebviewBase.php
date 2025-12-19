<?php

namespace Closetgeek\Stemdj;

use Evenement\EventEmitter;
use React\EventLoop\Loop;

use Closetgeek\Stemdj\Webview;

class WebviewBase
{

    public $zmq_event = null;
    
    public $webviews = [];
    public $webviewCount = 0;

    public $boundObjectWebviews = [];
    public $boundObjects = [];
    public $boundObjectEvents = [];

    public $boundObjectsCount = 0;

    public $autoClose = null;

    function add_webview(object $webview)
    {   
        $webview_objid = spl_object_id($webview);
        $this->webviews[$webview_objid] = $webview;

        ++$this->webviewCount;
    }
    
    function remove_webview(int|object $webview)
    {   
        
        if(is_int($webview))
        {
            $webview_objid = $webview;
       
        }else
        {
            $webview_objid = spl_object_id($webview);
        }

        foreach($this->boundObjectWebviews as $bound_objid => $ref_webview_objid)
        {
            if($ref_webview_objid == $webview_objid)
            {
                $this->unbind_object($bound_objid);
            }
        } 

        unset($this->webviews[$webview_objid]);

        --$this->webviewCount;

    }

    function bind_object(int $webview_objid, object $obj) 
    {
        $bound_objid = spl_object_id($obj);

        $this->boundObjectWebviews[$bound_objid] = $webview_objid;
        $this->boundObjects[$bound_objid] = $obj;
        ++$this->boundObjectsCount;
    }

    function unbind_object(int $objid) {

        if(isset($this->boundObjectEvents[$objid]))
        {
            $this->boundObjectEvents[$objid]->removeAllListeners();
            unset($this->boundObjectEvents[$objid]);
        }

        unset($this->boundObjectWebviews[$objid]);
        unset($this->boundObjects[$objid]);
        --$this->boundObjectsCount;
    }    

    // will be used for javascript eventing into PHP via JSON-RPC notices
    function on(int $id, string $event_name, callable $cb)
    {
        if(!isset($this->boundObjectEvents[$id]))
        {
            $this->boundObjectEvents[$id] = new EventEmitter();
        }

        $this->boundObjectEvents[$id]->on($event_name, $cb); 
    }

    function __construct($autoClose = true)
    {
        $this->autoClose = $autoClose;

        $zmq_context = \ZMQContext::acquire();

        $this->zmq_event = $zmq_event = new \ZMQSocket($zmq_context, \ZMQ::SOCKET_PULL);
        $this->zmq_event->bind("inproc:///tmp/event/webview/".$GLOBALS['_DECKNUMBER']);

        Loop::addReadStream($this->zmq_event, function ($zmq_event)  {

            $zmq_id = null;
            $message = $zmq_event->recv();

            if($zmq_event->getSockOpt(\ZMQ::SOCKOPT_RCVMORE))
            {
                //echo "ZMQ: recv MULTIPART\n";

                $zmq_id = $message;
                //echo "ZMQ ID IN PHP: {$zmq_id}\n";

                $zmq_event->recv();
                $message = $zmq_event->recv();
                //echo "ZMQ DATA IN PHP: {$message}\n";
            }

            if($zmq_id == null)
            {
                //echo "ZMQ: recv NOT MULTIPART\n";
            }

            $event = json_decode(trim($message))[0];

            if(isset($event->event))
            {
                if(isset($this->boundObjectEvents[$event->objid]))
                {
                    $args = [$event->event, (array)$event->args];
                    
                    // NOTE: $ret will equal false on error. The next question is how to return a useful
                    $ret = call_user_func_array(array($this->boundObjectEvents[$event->objid], "emit"), $args);
                
                }else
                {
                    trigger_error("RMI emit call from Javascript on Object that doesnt exist. This is likely a Javascript error.", E_USER_WARNING);
                }                
            
            }else if(isset($event->request))
            {
                // Note that the webview api forces serialized objects into an JSON array. This can be fixed with one of these two:
                // $message = json_encode(json_decode(trim($message))[0]);
                // $message = substr($message, 1, -1);
                
                $message = substr($message, 1, -1);
                $this->webviews[$event->objid]->zmq_requestor->sendmulti(["reqthr", "", $message]);

            }else if(isset($event->vdj))
            {
                // Note that the webview api forces serialized objects into an JSON array. This can be fixed with one of these two:
                // $message = json_encode(json_decode(trim($message))[0]);
                // $message = substr($message, 1, -1);
                
                $event = json_decode(trim($message))[0];

                $com_ret = null;
                switch($event->vdj)
                {
                    case "sc":
                        $com_ret = $this->webviews[$event->objid]->vdj->SendCommand($event->vdjscript);
                    break;
                    case "gi":
                        $com_ret = $this->webviews[$event->objid]->vdj->GetInfo($event->vdjscript);
                    break;
                    case "gsi":
                        $com_ret = $this->webviews[$event->objid]->vdj->GetStringInfo($event->vdjscript);
                    break;
                }

                $event->result = $com_ret;

                $command = sprintf('window.req_promises[%d].resolve(%s)', $event->seq, json_encode((object)$event));

                $this->webviews[$event->objid]->_vdjwebview->send($command);

            }else if(isset($event->method))
            {
                $json_resp_obj = [];

                $json_resp_obj['objid'] = $event->objid;
                $json_resp_obj['seq'] = $event->seq;                

                // THIS IS THE POINT WHERE ERRORS NEED TO BE SET TO REJECT. THE ACTUAL REJECT WILL BE IN $command = sprintf('...reject(%s) 
                // ONE PROBLEM IS `call_user_func_array` s syncronious, even if calling a non-blocking function. It will not respond
                // predicltibly enough in the case of an error for a general purpose pattern. This means that timeout should be on the 
                // Javasctipt side. Such timeout should also be logged, including as much RPC call infotmation as possible.
                if(isset($this->boundObjects[$event->objid]))
                {
                    error_clear_last();

                    $result = call_user_func_array(array($this->boundObjects[$event->objid], $event->method), (array)$event->args);

                    if (($error = error_get_last()) != null) {
                        $json_resp_obj['error'] = $error;
                    }else {
                        $json_resp_obj['result'] = $result;
                    }

                }else
                {
                    trigger_error("RMI call from Javascript on Object that doesnt exist. This is likely a Javascript error.", E_USER_WARNING);
                    $json_resp_obj['error'] = error_get_last();
                }

                // https://web.archive.org/web/20201201091748/https://medium.com/@JonasJancarik/handling-those-unhandled-promise-rejections-when-using-javascript-async-await-and-ifee-5bac52a0b29f

                if(isset($json_resp_obj['result'])) {
                    $command = sprintf('window.json_rpc_promises[%d][%d].resolve(%s)', $event->objid, $event->seq, json_encode((object)$json_resp_obj));
                }else {
                    $command = sprintf('window.json_rpc_promises[%d][%d].reject(%s)', $event->objid, $event->seq, json_encode((object)$json_resp_obj));
                }

                $wv_id = $this->boundObjectWebviews[$event->objid];
                $this->webviews[$wv_id]->_vdjwebview->send($command);
            }
        });
    }

    function close()
    {
        foreach($this->boundObjects as $bobj)
        {
            $this->unbind_object($bobj);
        }

        foreach($this->webviews as $key => $wv)
        {
            $wv->close();
            unset($this->webviews[$key]);
        }        

        $endpoints = $this->zmq_event->getendpoints();
        foreach ($endpoints['connect'] as $dsn) {
            $this->zmq_event->disconnect($dsn);
        }
        foreach ($endpoints['bind'] as $dsn) {
            $this->zmq_event->unbind($dsn);
        }

        Loop::removeReadStream($this->zmq_event);

        unset($this->zmq_event);     
    }
};


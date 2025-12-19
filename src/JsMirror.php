<?php

/*
Everything needed to create a solid RPC is bellow. It needs the following capabilities however:

* JS to PHP invocation needs to verify that PHP classes extend 'js_rpc', and that only public methods are callable
* Needs a promise interface for both PHP and JS that allows reciving language of an RPC command to respond with
  a success or failure. JSON-RPC allows a 'success' responce and a 'failure' responce that can be allowed for this
  purpose
* Needs a way to instanctiate a given object "remotely"
* Needs a solid lifecycle. constructores will create the object remotely, destructors will destroy remotely. An 
  excetion is raised if not possible. Look into type script Symbol.dispose and the resulting code from Symbol.dispose
  block and constructor(). Look into Javascript throw and other error capacities.
  see https://www.typescriptlang.org/docs/handbook/release-notes/typescript-5-2.html


RMI concetps:
* will have client and servie ends, client can also be called caller and service the invoker.
* PHP client will call on javascript and will then suspend a fiber. The ReactPHP event loop will
  then unsuspend and wither pass the json-rpc responce. It may also call fiber::throw

* Javascript client will use async and await. invoke request will be called via ws_send, leaning on the reactphp
  event loop to read the event, decode, and then invoke using call_user_function. resoince from invoked function
  will be used to create a JSON-RPC responce which will then be passed into JS using webview_resolve. Note that
  json-rpc resonce can cause webview resolve to reject the promise on the await side
  * VERY IMPORTANT: 'How do I register a C++ function for Javascript?' https://github.com/webview/webview/issues/519

 THE NEXT QUESTION IS HOW TO USE evenement AND tiny-emitter. Note that it should be possible to create a PHP
   implementation of tiny-emitter that is a drop-                                                   in for evenment

  DO PHP SIDE FIRST, IE PHP INVLOKING A METHOD IN JS ON A JS OBJECT
* JSON-RPC has an 'id' for each rpc call. This id will be the element of an array for callback assotiated with the
  invocation, much like '$mainCallbacks' in Midi base. JS will need the eqivelnt
* PHP invocation side will have a loop similar to the new Midi class. Within this loop it will recive responces from
  JSON-RPC as either 'result' or 'error' will use these to fire the 'success' or 'error' element of the promise.
* ANOTHER OPTION IS TO USE COROUTINES
  https://www.npopov.com/2012/12/22/Cooperative-multitasking-using-coroutines-in-PHP.html
  for javascript see https://stackoverflow.com/questions/43547606/implementing-coroutine-control-flow-in-javascript
    The example in 'https://stackoverflow.com/q/43547606/1246037' has a function called "go()" that can be used
    for "scheduling" by getting called via cb_js_eval similarly to a genorator

    event better https://x.st/javascript-coroutines/


NOW:
Create Javascript client, PHP service. This will allow Javascript to call on PHP objects which is more important than
  PHP calling on Javascript objects. Note that PHP service API needs a way to event into Javascript, using event loop
  pattern and if possible a trusted event loop like tiny-emitter. This will create a solid feature set for extending
  javascript using PHP. Note that this will have two ways of initializing php service, one will be from Javascript 
  were a script will call into PHP to create the object, second will be where the object is initalized by a PHP 
  method and injected into JS before JS app starts. 


    // JS -> PHP // JS -> PHP // JS -> PHP // JS -> PHP // JS -> PHP // JS -> PHP // JS -> PHP // JS -> PHP // JS -> PHP 
// JS -> PHP // JS -> PHP // JS -> PHP // JS -> PHP // JS -> PHP // JS -> PHP // JS -> PHP // JS -> PHP // JS -> PHP 
// JS -> PHP // JS -> PHP // JS -> PHP // JS -> PHP // JS -> PHP // JS -> PHP // JS -> PHP // JS -> PHP // JS -> PHP 
// JS -> PHP // JS -> PHP // JS -> PHP // JS -> PHP // JS -> PHP // JS -> PHP // JS -> PHP // JS -> PHP // JS -> PHP 
// JS -> PHP // JS -> PHP // JS -> PHP // JS -> PHP // JS -> PHP // JS -> PHP // JS -> PHP // JS -> PHP // JS -> PHP 


// IN PHP:

    //// BID NOTE //// BID NOTE //// BID NOTE //// BID NOTE //// BID NOTE //// BID NOTE //// BID NOTE //// BID NOTE
    //// BID NOTE //// BID NOTE //// BID NOTE //// BID NOTE //// BID NOTE //// BID NOTE //// BID NOTE //// BID NOTE
    //// BID NOTE //// BID NOTE //// BID NOTE //// BID NOTE //// BID NOTE //// BID NOTE //// BID NOTE //// BID NOTE

    YOU CAN "EXTEND" JSON-RPC BY ADDING FIELDS... I DON'T THINK THE DEF BARS THIS
    FOR EXAMPLE "class" IN JSON-RPC TYPE "init" CAN BE TO CREATE OBJECT AND "success" CAN BE objid OF CLASS CREATED
    FROM THEN JSON-RPC CAN HAVE AN "objid" FIELD

    $mainObjects = [];
    Loop::addReadStream($this->zmq_event, function ($zmq_event)  {
        $message = $zmq_event->recv();
        
        if($message && $message[0] == "{") {
            $event = json_decode(trim($message));

            if($event->type == "init")
            {
                $obj = new $event->cls(); // $event->cls = '\Foo\Bar\MyClass'; see https://stackoverflow.com/a/73724110/1246037
                $objid = spl_object_id($obj);

                $mainObjects[$objid] = $obj;
            
            }if($event->type == "dest")
            {
                $mainObjects[$objid]->__destruct();
                unset($mainObjects[$objid]);
            
            }else if($event->type == "json_rpc")
            {
                $function = explode(":", $event->function);
                $objid = (int)$function[0];
                $function = $function[1];

                $json_resp = [];
                try {
                    $ret = call_user_func(array($this->mainObjects[$objid], $function), $event->args);
                    $json_resp['success'] = $ret;
                
                }catch(Exception $e)
                {
                    $json_resp['error'] = $e;
                }
            }
        }
    });


$wv->jsCommand("handle_json_resp('".json_encode($json_rpc)."');");

/// ALL THAT NEEDS TO BE DONE AT THIS POINT IS FIND OUT HOW TO yield (OR SIMILAR) RATHER THAN USE CALLBACKS

// END OF JS -> PHP // END OF JS -> PHP // END OF JS -> PHP // END OF JS -> PHP // END OF JS -> PHP // END OF JS -> PHP 
// END OF JS -> PHP // END OF JS -> PHP // END OF JS -> PHP // END OF JS -> PHP // END OF JS -> PHP // END OF JS -> PHP 
// END OF JS -> PHP // END OF JS -> PHP // END OF JS -> PHP // END OF JS -> PHP // END OF JS -> PHP // END OF JS -> PHP 
// END OF JS -> PHP // END OF JS -> PHP // END OF JS -> PHP // END OF JS -> PHP // END OF JS -> PHP // END OF JS -> PHP 

NOTE THAT BOTH NEED TO HAVE A REMOTER Evenement/tiny-emmit
* https://github.com/igorw/evenement
* https://github.com/scottcorgan/tiny-emitter/tree/master

These will allow php to emit event into javascript and visa versa

// PHP -> JS // PHP -> JS // PHP -> JS // PHP -> JS // PHP -> JS // PHP -> JS // PHP -> JS // PHP -> JS // PHP -> JS 
The revers will be pretty possible within JS, with these exceptions:
* js doent have object ids. You will need to create a similar scheme and increment objid for each objects used for RMI
* for cases where you want to "bind" an existing object it will be done as
    
    // from PHP as Bind object request (rather than init)
    json_rpc_req = {jsonrpc:2, "bind":"WebMIDI" id:3} // id is valid json-rpc id

    if(json_rpc_req->bind)
    {
        objid = ++objids;
        
        mainObjects[objid] = window[json_rpc_req->bind]; // window['WebMIDI']
        
        json_rpc_resp = {jsonrpc:2, objid:objid id:json_rpc_req->id}
        
        ws_send(JSON.stringify(json_rpc_resp))
    }


// BIG NOTE // BIG NOTE // BIG NOTE // BIG NOTE // BIG NOTE // BIG NOTE // BIG NOTE // BIG NOTE // BIG NOTE 
It should also be possible for PGP (or JS) to MAKE a client create an RMI object, for example:
    1) asls-studio is loaded into webview
    2) a show object (show.model.js) is created within Vue app.
    3) a JSON-RPC bind request is added directrly after show object is created and show object is bound for php rmi CLIENT,
       meaning php will recive the bind request and make a JS mirror that PHP can call methods on, or cast events into the
       show object.

*/

/*
Next question is how to handle this using promisies in PHP. Each JS callin function is able to have a callback that is triggered using webviews seq/req concept (?)
To use this properly the PHP function must call "webview_return()" with the original seq pointer, and a status of 0 (success) or 1 (failure), and JSON encoded args that are
    used within the JS promise. This will likely be done best using ReactPHP/Promise. While this may require s change in parrtern for RPC itself, both ends will follow the
    same patern which will help brige the JS/PHP gap as they will both be using the same async promise based model.

    The same will be true when reversed (PHP calling a JS method)
*/

namespace Closetgeek\Stemdj;

Class JsMirror 
{
    static function wv_reflect(string|object $rfe) : array
    {
        if(is_string($rfe)) {
            $rf = new \ReflectionClass($rfe);
        }else {
            $rf = new \ReflectionObject($rfe);   
            $root['objid'] = spl_object_id($rfe);
        }

        $root['name'] = $rf->name;

        $rf_methods = $rf->getMethods();

        for($i = 0; $i < count($rf_methods); $i++)
        {
            if($rf_methods[$i]->name[0] == "_" || $rf->getMethod($rf_methods[$i]->name)->isPublic() != true)
            {
                continue;
            }

            $root['methods'][$i]['name'] = $rf_methods[$i]->name;
            
            $ret_obj = $rf->getMethod($rf_methods[$i]->name)->getReturnType();

            if($ret_obj == null)
            {
                throw new Exception('Each method return must be a named type');
            }

            if($ret_obj->getName() == "object")
                throw new Exception('RPC cannot handle objects as a return value');

            $root['methods'][$i]['return_type'] = $ret_obj->getName();
            $root['methods'][$i]['return_allow_null'] = $ret_obj->allowsNull();

            $params_obj = $rf->getMethod($rf_methods[$i]->name)->getParameters();
            

            for($ii = 0; $ii < count($params_obj); $ii++)
            {
                $param_obj = $params_obj[$ii];
                $root['methods'][$i]['params'][$ii]['name'] = $param_obj->getName();
                $root['methods'][$i]['params'][$ii]['optional'] = $param_obj->isOptional();

                $type_obj = $param_obj->getType();

                if($type_obj == null)
                {
                    throw new Exception('Each method parameter must be a named type');
                }

                $type_name =  $type_obj->getName();
            
                if($type_name == "object")
                    throw new Exception('RPC cannot handle objects as a parameter');

                $root['methods'][$i]['params'][$ii]['type'] = $type_obj->getName();
                $root['methods'][$i]['params'][$ii]['allow_null'] = $type_obj->allowsNull();
                    
            }
        }

        return $root;
    }

    static function create_js_mirror(string|int $js_inst_name, array $ref_obj) : string
    {
        if(is_int($js_inst_name))
        {
            $js_inst_name = "_".$js_inst_name;
        }
        
        $js_string = "";

        $js_string .= "/*!\n";
        $js_string .=  "* EventEmitter v5.2.9 - git.io/ee\n";
        $js_string .=  "* Unlicense - http://unlicense.org/\n";
        $js_string .=  " * Oliver Caldwell - https://oli.me.uk/\n";
        $js_string .=  " * @preserve\n";
        $js_string .=  " */\n\n";
        $js_string .=  '!function(e){"use strict";function t(){}function n(e,t){for(var n=e.length;n--;)if(e[n].listener===t)return n;return-1}function r(e){return function(){return this[e].apply(this,arguments)}}function i(e){return"function"==typeof e||e instanceof RegExp||!(!e||"object"!=typeof e)&&i(e.listener)}var s=t.prototype,o=e.EventEmitter;s.getListeners=function(e){var t,n,r=this._getEvents();if(e instanceof RegExp){t={};for(n in r)r.hasOwnProperty(n)&&e.test(n)&&(t[n]=r[n])}else t=r[e]||(r[e]=[]);return t},s.flattenListeners=function(e){var t,n=[];for(t=0;t<e.length;t+=1)n.push(e[t].listener);return n},s.getListenersAsObject=function(e){var t,n=this.getListeners(e);return n instanceof Array&&(t={},t[e]=n),t||n},s.addListener=function(e,t){if(!i(t))throw new TypeError("listener must be a function");var r,s=this.getListenersAsObject(e),o="object"==typeof t;for(r in s)s.hasOwnProperty(r)&&-1===n(s[r],t)&&s[r].push(o?t:{listener:t,once:!1});return this},s.on=r("addListener"),s.addOnceListener=function(e,t){return this.addListener(e,{listener:t,once:!0})},s.once=r("addOnceListener"),s.defineEvent=function(e){return this.getListeners(e),this},s.defineEvents=function(e){for(var t=0;t<e.length;t+=1)this.defineEvent(e[t]);return this},s.removeListener=function(e,t){var r,i,s=this.getListenersAsObject(e);for(i in s)s.hasOwnProperty(i)&&-1!==(r=n(s[i],t))&&s[i].splice(r,1);return this},s.off=r("removeListener"),s.addListeners=function(e,t){return this.manipulateListeners(!1,e,t)},s.removeListeners=function(e,t){return this.manipulateListeners(!0,e,t)},s.manipulateListeners=function(e,t,n){var r,i,s=e?this.removeListener:this.addListener,o=e?this.removeListeners:this.addListeners;if("object"!=typeof t||t instanceof RegExp)for(r=n.length;r--;)s.call(this,t,n[r]);else for(r in t)t.hasOwnProperty(r)&&(i=t[r])&&("function"==typeof i?s.call(this,r,i):o.call(this,r,i));return this},s.removeEvent=function(e){var t,n=typeof e,r=this._getEvents();if("string"===n)delete r[e];else if(e instanceof RegExp)for(t in r)r.hasOwnProperty(t)&&e.test(t)&&delete r[t];else delete this._events;return this},s.removeAllListeners=r("removeEvent"),s.emitEvent=function(e,t){var n,r,i,s,o=this.getListenersAsObject(e);for(s in o)if(o.hasOwnProperty(s))for(n=o[s].slice(0),i=0;i<n.length;i++)r=n[i],!0===r.once&&this.removeListener(e,r.listener),r.listener.apply(this,t||[])===this._getOnceReturnValue()&&this.removeListener(e,r.listener);return this},s.trigger=r("emitEvent"),s.emit=function(e){var t=Array.prototype.slice.call(arguments,1);return this.emitEvent(e,t)},s.setOnceReturnValue=function(e){return this._onceReturnValue=e,this},s._getOnceReturnValue=function(){return!this.hasOwnProperty("_onceReturnValue")||this._onceReturnValue},s._getEvents=function(){return this._events||(this._events={})},t.noConflict=function(){return e.EventEmitter=o,t},"function"==typeof define&&define.amd?define(function(){return t}):"object"==typeof module&&module.exports?module.exports=t:e.EventEmitter=t}("undefined"!=typeof window?window:this||{});';
        $js_string .= "\n";

        $js_string .= sprintf("%s = new class _%s {\n", $js_inst_name, $ref_obj['name']);

        $js_string .= <<<EOD
            
            constructor() {
                this.objid = $ref_obj[objid]
                this.seqcount = 0;
                this.promises = [];

                this.phpevents = new EventEmitter();

                this.phpevents.on('test', (arg1, arg2, arg3) => {
                    this.phpemit("test", [arg1, arg3, arg3]);
                    console.log(arg1);
                    console.log(arg2);
                    console.log(arg3);                
                });

                if(typeof window.json_rpc_promises == "undefined")
                {
                    window.json_rpc_promises = [];
                }

                if(typeof window.json_rpc_promises[this.objid] == "undefined")
                {
                    window.json_rpc_promises[this.objid] = [];
                }        
            }

            phpemit(event_name, ...args) {
                console.log("trying phpemit")
                
                if(args.length == 0)
                    args = null;
                
                var seq = this.seqcount++;           
                var json_rpc_req = {
                    seq: seq,
                    objid: this.objid,
                    event: event_name,
                    args: [args]
                }

                wv_send(json_rpc_req);
            }    
            

        EOD;

        foreach($ref_obj['methods'] as $method)
        {
            

            $js_string .= sprintf("\n\n\tasync %s(", $method['name']);
            for($i = 0; $i < count ($method['params']); $i++)
            {
                if($i != count($method['params'])-1)
                    $js_string .= sprintf("%s, ", $method['params'][$i]['name']);
                else
                    $js_string .= sprintf("%s) {", $method['params'][$i]['name']);
            }

            $js_string .= sprintf("\n\t\tif(arguments.length !=  %d) {", count($method['params']));
            $js_string .=  sprintf("\n\t\t\tthrow new Error('Parameter count must be %d!');", count($method['params']));
            $js_string .=  "\n\t\t}";

            /*
            for($i = 0; $i < count ($method['params']); $i++)
            {       
                    $type =  $method['params'][$i]['type'];
                    
                    if($type == "float" || $type == "int")
                        $type = "number";

                    if($type == "bool")
                        $type = "boolean";

                    if($method['params'][$i]['allow_null'])
                    {
                        $js_string .= sprintf("\n\t\tif(typeof arguments[%d] !== '%s' && arguments[%d] !== null) {", $i, $type, $i);
                            
                    }else
                    {
                        $js_string .= sprintf("\n\t\tif(typeof arguments[%d] !== '%s' ) {", $i, $type);
                    }
                    $js_string .=  sprintf("\n\t\t\tthrow new Error('Parameter #%d (%s) must be a %s!');", $i+1, $method['params'][$i]['name'], $type);
                    $js_string .=  "\n\t\t}";
            }
            */
            $js_string .= <<<EOD
            

                    var seq = this.seqcount++;
                    var json_rpc_req = {
                        seq: seq,
                        objid: this.objid,
                        method: '$method[name]',
                        args: arguments,
                    }

                    wv_send(json_rpc_req)

                    var promise = new Promise((resolve, reject) => {
                    window.json_rpc_promises[this.objid][seq] = {
                            resolve: resolve,
                            reject: reject,
                        };
                    });
                
                    let json_rpc_resp = await promise.catch((e) => { 
                        delete window.json_rpc_promises[e.objid][e.seq]
                        throw(e);
                    });
                    
                    delete window.json_rpc_promises[json_rpc_resp.objid][json_rpc_resp.seq]

                    if(typeof json_rpc_resp.result != "undefined") {
                        return json_rpc_resp.result;
                    }else if(typeof json_rpc_resp.error != "undefined") {
                        return json_rpc_resp.error;
                    }else {
                        console.log("JSON-RPC ERROR");
                        throw(json_rpc_resp);
                    }
            EOD;
        
            $js_string .= "\n\t}";

        }

        $js_string .= "\n}\n";

        return $js_string;

    }
}
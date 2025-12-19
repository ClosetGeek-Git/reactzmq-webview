<?php

require __DIR__ . '/vendor/autoload.php';

use Closetgeek\Stemdj\ReactPHPZMQPollLoop;

use Closetgeek\Stemdj\JsMirror;
use Closetgeek\Stemdj\Webview;

$zmq_context = ZMQContext::acquire();

$react_loop = new ReactPHPZMQPollLoop();
React\EventLoop\Loop::set($react_loop);


class VDJArtNet
{
    public $client = null;

    public function __construct()
    {
    }

    public function connect(string $host, int $port) : ?bool
    {
        $this->client = new ArtNetClient($host, $port);
        return true;
    }

    public function broadcast(string $packet) : ?bool
    {  
        $packet = json_decode($packet, true);
        $this->client->broadcast($packet);
        return true;
    }

    public function broadcast_raw(string $packet) : ?bool
    {  
        $this->client->broadcast_raw($packet);
        return true;
    }    
}

$art_net = new VDJArtNet();
$js_ref = JsMirror::wv_reflect($art_net);
file_put_contents('dist\webview.js', JsMirror::create_js_mirror('VDJArtNet', $js_ref));

$webview = new Webview($vdj, "VDJ - ASLS Studio", "http://stemdist.example/index.html");

$webview->bind_object("VDJArtNet", $art_net);
$webview->set_event_method("VDJArtNet", "phpevents", "emitEvent");

$react_loop->run();

$webview->close();

echo "PHP Ending Execution\n";

?>
<?php

namespace Closetgeek\Stemdj;

use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use React\EventLoop\SignalsHandler;

use React\EventLoop\Tick\FutureTickQueue;
use React\EventLoop\Timer\Timer;
use React\EventLoop\Timer\Timers;


define("ZMQ_HAUSNUMERO", 156384712);
define("ENOTSUP", ZMQ_HAUSNUMERO + 1);
define("EPROTONOSUPPORT", ZMQ_HAUSNUMERO + 2);
define("ENOBUFS", ZMQ_HAUSNUMERO + 3);
define("ENETDOWN", ZMQ_HAUSNUMERO + 4);
define("EADDRINUSE", ZMQ_HAUSNUMERO + 5);
define("EADDRNOTAVAIL", ZMQ_HAUSNUMERO + 6);
define("ECONNREFUSED", ZMQ_HAUSNUMERO + 7);
define("EINPROGRESS", ZMQ_HAUSNUMERO + 8);
define("ENOTSOCK", ZMQ_HAUSNUMERO + 9);
define("EMSGSIZE", ZMQ_HAUSNUMERO + 10);
define("EAFNOSUPPORT", ZMQ_HAUSNUMERO + 11);
define("ENETUNREACH", ZMQ_HAUSNUMERO + 12);
define("ECONNABORTED", ZMQ_HAUSNUMERO + 13);
define("ECONNRESET", ZMQ_HAUSNUMERO + 14);
define("ENOTCONN", ZMQ_HAUSNUMERO + 15);
define("ETIMEDOUT", ZMQ_HAUSNUMERO + 16);
define("EHOSTUNREACH", ZMQ_HAUSNUMERO + 17);
define("ENETRESET", ZMQ_HAUSNUMERO + 18);
//  Native 0MQ error codes                                 
define("EFSM", ZMQ_HAUSNUMERO + 51);
define("ENOCOMPATPROTO", ZMQ_HAUSNUMERO + 52);
define("ETERM", ZMQ_HAUSNUMERO + 53);
define("EMTHREAD", ZMQ_HAUSNUMERO + 54);

final class ReactPHPZMQPollLoop implements LoopInterface{
    const MS = 1000;

    private $futureTickQueue;
    private $timers;
    private $readStreams = array();
    private $readListeners = array();
    private $writeStreams = array();
    private $writeListeners = array();
    private $running;
    private $pcntl = false;
    private $pcntlPoll = false;
    private $signals;

    private $zmq_poller = null;

    public function __construct() {
        $this->futureTickQueue = new FutureTickQueue();
        $this->timers = new Timers();
        $this->pcntl = function_exists('pcntl_signal') && function_exists('pcntl_signal_dispatch');
        $this->pcntlPoll = $this->pcntl && !function_exists('pcntl_async_signals');
        $this->signals = new SignalsHandler();
        if ($this->pcntl && !$this->pcntlPoll) {
            pcntl_async_signals(true);
        }
        $this->zmq_poller = new \ZMQPoll();
    }

    public function addReadStream($stream, $listener) {
        if (is_object($stream)) {
            $key = spl_object_id($stream);
        } else {
            $key = (string)$stream;
        }

        if (!isset($this->readStreams[$key])) {
            if (isset($this->writeStreams[$key])) {
                $this->zmq_poller->remove($this->writeStreams[$key]);
                $poll_id = $this->zmq_poller->add($stream, \ZMQ::POLL_IN | \ZMQ::POLL_OUT);    
                $this->writeStreams[$key] = $poll_id;
                $this->readStreams[$key] = $poll_id;

            } else {
                $poll_id = $this->zmq_poller->add($stream, \ZMQ::POLL_IN);
                $this->readStreams[$key] = $poll_id;
            }
            $this->readListeners[$key] = $listener;
        }
    }

    public function addWriteStream($stream, $listener) {
        if (is_object($stream)) {
            $key = spl_object_id($stream);
        } else {
            $key = (string)$stream;
        }
        if (!isset($this->writeStreams[$key])) {

            if (isset($this->readStreams[$key])) {
                $this->zmq_poller->remove($this->readStreams[$key]);
                $poll_id = $this->zmq_poller->add($stream, \ZMQ::POLL_IN | \ZMQ::POLL_OUT);
                $this->readStreams[$key] = $poll_id;
                $this->writeStreams[$key] = $poll_id;
            } else {
                $poll_id = $this->zmq_poller->add($stream, \ZMQ::POLL_OUT);
                $this->writeStreams[$key] = $poll_id;
            }
            $this->writeListeners[$key] = $listener;
        }
    }

    public function removeReadStream($stream) {
        if($this->running != false)
        {
            if (is_object($stream)) {
                $key = spl_object_id($stream);
            } else {
                $key = (string)$stream;
            }
            if (isset($this->writeStreams[$key])) {
                $this->zmq_poller->remove($this->writeStreams[$key]);
                $poll_id = $this->zmq_poller->add($stream, \ZMQ::POLL_OUT);
                $this->writeStreams[$key] = $poll_id; 
            } else {
                $this->zmq_poller->remove($this->readStreams[$key]);
            }
            unset($this->readStreams[$key], $this->readListeners[$key]);
        }
    }

    public function removeWriteStream($stream) {

        if (is_object($stream)) {
            $key = spl_object_id($stream);
        } else {
            $key = (string)$stream;
        }
        if (isset($this->readStreams[$key])) {

            $this->zmq_poller->remove($this->readStreams[$key]);

            $poll_id = $this->zmq_poller->add($stream, \ZMQ::POLL_IN); 
            $this->readStreams[$key] = $poll_id;  
        } else {
            $this->zmq_poller->remove($this->writeStreams[$key]);
        }
        unset($this->writeStreams[$key], $this->writeListeners[$key]);
    }

    public function addTimer($interval, $callback) {
        $timer = new Timer($interval, $callback, false);
        $this->timers->add($timer);
        return $timer;
    }

    public function addPeriodicTimer($interval, $callback) {
        $timer = new Timer($interval, $callback, true);
        $this->timers->add($timer);
        return $timer;
    }

    public function cancelTimer(TimerInterface $timer) {
        $this->timers->cancel($timer);
    }

    public function futureTick($listener) {
        $this->futureTickQueue->add($listener);
    }

    public function addSignal($signal, $listener) {
        if ($this->pcntl === false) {
            throw new \BadMethodCallException('Event loop feature "signals" isn\'t supported by the "ZMQPollLoop"');
        }
        $first = $this->signals->count($signal) === 0;
        $this->signals->add($signal, $listener);
        if ($first) {
            pcntl_signal($signal, array($this->signals, 'call'));
        }
    }

    public function removeSignal($signal, $listener) {
        if (!$this->signals->count($signal)) {
            return;
        }
        $this->signals->remove($signal, $listener);
        if ($this->signals->count($signal) === 0) {
            pcntl_signal($signal, \SIG_DFL);
        }
    }

    public function run() {
        $this->running = true;
        while ($this->running) {
            $this->futureTickQueue->tick();
            $this->timers->tick();
            if (!$this->running || !$this->futureTickQueue->isEmpty()) {
                $timeout = 0;
                // echo "1 (".$timeout.")\n";

            } elseif ($scheduledAt = $this->timers->getFirst()) {
                $timeout = $scheduledAt - $this->timers->getTime();
                // echo "2 (".$timeout.")\n";
                if ($timeout < 0) {
                   // "Here 3 (".$timeout.")\n";
                    $timeout = 0;
                } else {
                   // echo "4 (".$timeout.")\n";
                    /*$timeout = intval(($timeout));*/
                   // echo "5 (".$timeout.")\n";
                }
            } elseif ($this->readStreams || $this->writeStreams || !$this->signals->isEmpty()) {
                $timeout = null;
            } else {
                break;
            }
            // echo "6 (".$timeout.")\n";
            $this->waitForActivity((int)($timeout*1000));
        }
    }

    public function stop() {  
        foreach($this->writeStreams as $key => $value) {
            if ($this->zmq_poller->remove($this->writeStreams[$key]) !== true) {
                echo 'err';
            }
            unset($this->writeStreams[$key], $this->writeListeners[$key]);
            if(is_set($this->readStreams[$key]))
                unset($this->readStreams[$key], $this->readStreams[$key]);
        }
        foreach($this->readStreams as $key => $value) {
            if ($this->zmq_poller->remove($this->readStreams[$key]) !== true) {
                echo 'err';
            }
            unset($this->readStreams[$key], $this->readStreams[$key]);
        }
        $this->running = false;
    }

    private function waitForActivity($timeout) {
        if ($this->readStreams || $this->writeStreams) {
            $read = $write = array();
            $ret = NULL;
            try {
                $ret = $this->zmq_poller->poll($read, $write, $timeout === null ? -1 : $timeout);
                $errors = $this->zmq_poller->getLastErrors();
            } catch (\ZMQPollException $e) {
                if($e->getCode() == ETERM)
                {  
                    trigger_error("Encountered unhandled ETERM. Stopping ZMQPollLoop", E_USER_NOTICE);
                    $this->stop();

                    // NEED TO LOOP THROUGH $this->readStreams and $this->writeStreams calling read with no blocking
                    // and A handle data using callback (such as bellow) if it works, or B handle error (check and
                    // remove socket if unrecoverable. LOG LOG LOG

                    return false;
                }
            }
            
            if ($this->pcntlPoll) {
                pcntl_signal_dispatch();
            }
            foreach ($read as $stream)  {
                if (is_object($stream)) {
                    $key = spl_object_id($stream);
                } else {
                    $key = (string)$stream;
                }
                if (isset($this->readListeners[$key])) {
                    call_user_func($this->readListeners[$key], $stream);
                }
            }
            foreach ($write as $stream) {
                if (is_object($stream)) {
                    $key = spl_object_id($stream);
                } else {
                    $key = (string)$stream;
                }
                if (isset($this->writeListeners[$key])) {
                    call_user_func($this->writeListeners[$key], $stream);
                }
            }
            return $ret;
        }
        if ($timeout > 0) {
            usleep($timeout);
        } elseif ($timeout === null) {
            sleep(PHP_INT_MAX);
        }        
    }
}

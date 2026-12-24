<?php

class ThrowingWakeupValue {
    public function __wakeup(): void {
        throw new RuntimeException('Wakeup failed');
    }
}

/* Runs a callback, once, while the client is unserializing a reply. */
class WakeupCallbackValue {
    public static $callback = null;
    public $id;

    public function __construct($id) {
        $this->id = $id;
    }

    public function __wakeup(): void {
        if (($callback = self::$callback) !== null) {
            self::$callback = null;
            $callback();
        }
    }
}

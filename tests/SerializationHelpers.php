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

/* Runs a callback, once, while an argument is converted to a string. */
class StringCallbackValue {
    public static $callback = null;
    private $value;

    public function __construct($value) {
        $this->value = $value;
    }

    public function __toString(): string {
        if (($callback = self::$callback) !== null) {
            self::$callback = null;
            $callback();
        }

        return $this->value;
    }
}

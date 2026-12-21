<?php

class ThrowingWakeupValue {
    public function __wakeup(): void {
        throw new RuntimeException('Wakeup failed');
    }
}

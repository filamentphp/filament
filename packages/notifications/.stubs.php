<?php

namespace Livewire\Features\SupportTesting {

    use Filament\Notifications\Notification;

    class Testable {
        public function assertNotified(Notification | string | null $notification = null): static {}
        
        public function assertNotNotified(Notification | string | null $notification = null): static {}
    }

}

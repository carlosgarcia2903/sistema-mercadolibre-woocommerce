<?php

namespace App\Services\Channels;

class FalabellaPublisher extends UnimplementedPublisher
{
    public function platform(): string
    {
        return 'falabella';
    }
}

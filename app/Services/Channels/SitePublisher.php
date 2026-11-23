<?php

namespace App\Services\Channels;

class SitePublisher extends UnimplementedPublisher
{
    public function platform(): string
    {
        return 'site';
    }
}

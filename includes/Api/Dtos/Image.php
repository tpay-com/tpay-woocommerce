<?php

namespace Tpay\Api\Dtos;

defined('ABSPATH') || exit();

class Image
{
    /** @var string */
    public $url;

    public function __construct(string $url)
    {
        $this->url = $url;
    }
}

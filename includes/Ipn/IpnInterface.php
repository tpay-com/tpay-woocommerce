<?php

namespace Tpay\Ipn;

defined('ABSPATH') || exit();

interface IpnInterface
{
    public function handle($notification): void;
}

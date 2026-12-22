<?php

namespace Tpay\Api;

defined('ABSPATH') || exit();

use InvalidArgumentException;
use Throwable;
use Tpay\Api\Dtos\Channel;
use Tpay\Api\Dtos\Constraint;
use Tpay\Api\Dtos\Group;
use Tpay\Api\Dtos\Image;
use Tpay\Helpers\Cache;
use Tpay\TpayLogger;

class Transactions
{
    protected const CHANNELS_CACHE_KEY = 'tpay_channels';

    protected $cache;
    protected $logger;
    protected $client;
    protected static $microCache = [];

    public function __construct(Client $client, Cache $cache)
    {
        $this->cache = $cache;
        $this->logger = new TpayLogger();
        $this->client = $client;
    }

    public function channels()
    {
        $scopeId = method_exists($this->client, 'getScopeId') ? $this->client->getScopeId() : 'global';
        $microKey = 'channels:'.$scopeId;

        if (isset(self::$microCache[$microKey])) {
            return self::$microCache[$microKey];
        }

        $cached = $this->cache->get(self::CHANNELS_CACHE_KEY);
        if ($cached && is_array($cached) && $this->channelsValid($cached)) {
            self::$microCache[$microKey] = $cached;

            return $cached;
        }

        $transactionsApi = $this->getTransactionsApi();
        if (!$transactionsApi) {
            return [];
        }

        try {
            $result = $transactionsApi->getChannels();

            if (!isset($result['result']) || 'success' !== $result['result'] || !isset($result['channels']) || !is_array($result['channels'])) {
                $this->logger->error('Unable to retrieve channels from API');

                throw new InvalidArgumentException('Invalid channels payload from Tpay API');
            }

            $channels = array_map(function (array $channel) {
                return new Channel(
                    (int) $channel['id'],
                    $channel['name'],
                    $channel['fullName'],
                    new Image($channel['image']['url']),
                    $channel['available'],
                    $channel['onlinePayment'],
                    $channel['instantRedirection'],
                    array_map(function (array $group) {
                        return new Group((int) $group['id'], $group['name'], new Image($group['image']['url']));
                    }, $channel['groups']),
                    array_map(function (array $constraint) {
                        return new Constraint($constraint['field'], $constraint['type'], $constraint['value']);
                    }, $channel['constraints'])
                );
            }, $result['channels']);

            if (!$this->channelsValid($channels)) {
                throw new InvalidArgumentException('Unable to build channels list based on API response');
            }
        } catch (Throwable $e) {
            self::$microCache[$microKey] = [];

            return [];
        }
        $this->cache->set(self::CHANNELS_CACHE_KEY, $channels);
        self::$microCache[$microKey] = $channels;

        return $channels;
    }

    public static function resetMicroCache(): void
    {
        self::$microCache = [];
    }

    private function getTransactionsApi()
    {
        $api = $this->client->connect();

        return $api ? $api->transactions() : null;
    }

    private function channelsValid(array $cached)
    {
        $valid = true;
        array_walk($cached, function ($value, $key) use (&$valid) {
            if (!$value instanceof Channel) {
                $valid = false;
            }
        });

        return $valid;
    }
}

<?php

namespace Tpay\Helpers;

defined('ABSPATH') || exit();

class CardHelper
{
    protected const TABLE = 'tpay_cards';

    public function save_card(array $card, ?int $userId = null): bool
    {
        $userId = null === $userId ? (int) get_current_user_id() : $userId;

        if ($userId <= 0) {
            return false;
        }

        $rawShortCode = isset($card['card_short_code']) && is_scalar($card['card_short_code'])
            ? trim((string) $card['card_short_code'])
            : '';
        if (1 !== preg_match('/^\d{4}$/D', $rawShortCode)) {
            return false;
        }

        $rawCrc = isset($card['crc']) && is_scalar($card['crc']) ? trim((string) $card['crc']) : '';
        if ('' === $rawCrc || strlen($rawCrc) > 64 || 1 === preg_match('/[\x00-\x1F\x7F]/', $rawCrc)) {
            return false;
        }

        $result = DatabaseConnection::insert(self::TABLE, [
            'vendor' => $card['card_vendor'],
            'hash' => '',
            'short_code' => $rawShortCode,
            'crc' => $rawCrc,
            'user_id' => $userId,
        ]);

        return (bool) $result;
    }

    public static function get_card_by_id($card_id)
    {
        $userId = (int) get_current_user_id();
        $cardId = is_scalar($card_id) && 1 === preg_match('/^[1-9]\d*$/D', trim((string) $card_id))
            ? (int) trim((string) $card_id)
            : 0;

        if ($userId <= 0 || $cardId <= 0) {
            return false;
        }

        return DatabaseConnection::queryOne(
            "SELECT * FROM %i WHERE id = %d AND user_id = %d AND token IS NOT NULL AND token != '' AND (valid IS NULL OR valid != 0)",
            self::TABLE,
            $cardId,
            $userId
        );
    }

    public static function format_short_code($shortCode): string
    {
        $digits = preg_replace('/\D/', '', (string) $shortCode);
        if ('' === $digits) {
            return '';
        }

        return str_pad(substr($digits, -4), 4, '0', STR_PAD_LEFT);
    }

    public static function get_user_cards(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }

        $cards = DatabaseConnection::query(
            "SELECT id, vendor, short_code, token, source_order FROM %i WHERE user_id = %d AND token IS NOT NULL AND token != '' AND (valid IS NULL OR valid != 0) ORDER BY id ASC",
            self::TABLE,
            $userId
        );

        if (!is_array($cards)) {
            return [];
        }

        $result = [];
        foreach ($cards as $card) {
            if (!is_array($card) || empty($card['id']) || empty($card['token'])) {
                continue;
            }
            $result[(int) $card['id']] = [
                'id' => (int) $card['id'],
                'vendor' => (string) ($card['vendor'] ?? ''),
                'short_code' => self::format_short_code($card['short_code'] ?? ''),
                'token' => (string) $card['token'],
                'source_order' => isset($card['source_order']) ? (int) $card['source_order'] : 0,
            ];
        }

        return $result;
    }

    /**
     * Resolves the saved card for a subscription renewal order: prefers the card bound to the subscription's
     * initial/source order ID, falling back to the customer's most recently saved valid card.
     *
     * @param int[] $sourceOrderIds
     */
    public static function get_subscription_card(int $userId, array $sourceOrderIds = []): ?array
    {
        $cards = self::get_user_cards($userId);
        if (empty($cards)) {
            return null;
        }

        $normalizedSourceIds = array_values(array_unique(array_filter(
            array_map('intval', $sourceOrderIds),
            static function (int $id): bool {
                return $id > 0;
            }
        )));

        if (!empty($normalizedSourceIds)) {
            $matched = null;
            foreach ($cards as $card) {
                if (in_array((int) ($card['source_order'] ?? 0), $normalizedSourceIds, true)) {
                    $matched = $card;
                }
            }
            if (null !== $matched) {
                return $matched;
            }
        }

        $lastCard = end($cards);

        return is_array($lastCard) ? $lastCard : null;
    }

    public function update_card_token($user_id, $crc, $token, $order_id)
    {
        $user_id = (int) $user_id;

        if ($user_id <= 0 || !is_string($token) || '' === trim($token)) {
            return;
        }

        $card_id = DatabaseConnection::queryVar(
            'SELECT id FROM %i WHERE crc = %s AND user_id = %d ORDER BY id DESC LIMIT 1',
            self::TABLE,
            (string) $crc,
            $user_id
        );

        if ($card_id) {
            DatabaseConnection::update(
                self::TABLE,
                ['token' => trim($token), 'source_order' => (int) $order_id, 'valid' => 1],
                ['id' => (int) $card_id]
            );
        }
    }
}

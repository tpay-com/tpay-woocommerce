<?php

namespace Tpay\Tests\Unit;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tpay\Helpers\CardHelper;
use Tpay\TpaySF;

/**
 * Saved cards belong to a customer account: nothing is saved, tokenised or read for user_id 0 (guest), so a card of
 * a guest order is not stored and rows with user_id 0 (saved by older versions) are never offered or charged.
 */
class CardUserIdTest extends TestCase
{
    private const CARD = ['card_vendor' => 'visa', 'card_short_code' => '1111', 'crc' => 'crc_1'];

    /** @var CardFakeWpdb */
    private $wpdb;

    protected function setUp(): void
    {
        $GLOBALS['wpdb'] = $this->wpdb = new CardFakeWpdb();
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wpdb'], $GLOBALS['tpay_test_current_user_id']);
    }

    public function testCardOfALoggedInCustomerIsSaved()
    {
        $GLOBALS['tpay_test_current_user_id'] = 7;

        $this->assertTrue((new CardHelper())->save_card(self::CARD));
        $this->assertSame(7, $this->wpdb->inserts[0]['data']['user_id']);
    }

    public function testCardOfTheOrderCustomerIsSaved()
    {
        $GLOBALS['tpay_test_current_user_id'] = 0;

        $this->assertTrue((new CardHelper())->save_card(self::CARD, 9));
        $this->assertSame(9, $this->wpdb->inserts[0]['data']['user_id']);
    }

    public function testCardOfAGuestIsNotSaved()
    {
        $GLOBALS['tpay_test_current_user_id'] = 0;

        $this->assertFalse((new CardHelper())->save_card(self::CARD));
        $this->assertSame([], $this->wpdb->inserts);
    }

    /** A guest order paid while someone is logged in: the card is not attached to the logged-in account. */
    public function testCardOfAGuestOrderIsNotSavedForTheLoggedInUser()
    {
        $GLOBALS['tpay_test_current_user_id'] = 7;

        $this->assertFalse((new CardHelper())->save_card(self::CARD, 0));
        $this->assertSame([], $this->wpdb->inserts);
    }

    public function testTokenIsStoredForTheCardOfTheOrderCustomer()
    {
        $this->wpdb->var = '15';

        (new CardHelper())->update_card_token(9, 'crc_1', 'tok', 100);

        $this->assertStringContainsString("crc = 'crc_1' AND user_id = 9", $this->wpdb->queries[0]);
        $this->assertSame([['data' => ['token' => 'tok', 'source_order' => 100, 'valid' => 1], 'where' => ['id' => 15]]], $this->wpdb->updates);
    }

    public function testTokenOfAGuestOrderIsIgnored()
    {
        $this->wpdb->var = '15';

        foreach ([0, '0', null] as $userId) {
            (new CardHelper())->update_card_token($userId, 'crc_1', 'tok', 100);
        }

        $this->assertSame([], $this->wpdb->queries);
        $this->assertSame([], $this->wpdb->updates);
    }

    public function testCardsOfACustomerAreRead()
    {
        $this->wpdb->rows = [['id' => '3', 'vendor' => 'visa', 'short_code' => '123', 'token' => 'tok', 'source_order' => '100']];

        $this->assertSame(
            [3 => ['id' => 3, 'vendor' => 'visa', 'short_code' => '0123', 'token' => 'tok', 'source_order' => 100]],
            CardHelper::get_user_cards(9)
        );
        $this->assertStringContainsString('WHERE user_id = 9 AND token IS NOT NULL', $this->wpdb->queries[0]);
    }

    public function testCardsOfUserZeroAreNeverRead()
    {
        $this->wpdb->rows = [['id' => '3', 'vendor' => 'visa', 'short_code' => '1111', 'token' => 'legacy']];

        $this->assertSame([], CardHelper::get_user_cards(0));
        $this->assertSame([], CardHelper::get_user_cards(-1));
        $this->assertSame([], $this->wpdb->queries);
    }

    public function testSavedCardIsNotReadForAGuest()
    {
        $GLOBALS['tpay_test_current_user_id'] = 0;
        $this->wpdb->row = ['id' => '3', 'token' => 'legacy'];

        $this->assertFalse(CardHelper::get_card_by_id(3));
        $this->assertSame([], $this->wpdb->queries);
    }

    public function testSavedCardIsReadOnlyForItsCustomer()
    {
        $GLOBALS['tpay_test_current_user_id'] = 7;
        $this->wpdb->row = ['id' => '3', 'token' => 'tok'];

        $this->assertSame(['id' => '3', 'token' => 'tok'], CardHelper::get_card_by_id(3));
        $this->assertStringContainsString('WHERE id = 3 AND user_id = 7 AND token IS NOT NULL', $this->wpdb->queries[0]);
    }

    /** The card list of the checkout and the subscription renewal (TpaySF::userCards()). */
    public function testCheckoutCardListIsEmptyForAGuest()
    {
        $this->wpdb->rows = [['id' => '3', 'vendor' => 'visa', 'short_code' => '1111', 'token' => 'legacy']];
        $GLOBALS['tpay_test_current_user_id'] = 0;

        $this->assertSame([], $this->userCards(null));
        $this->assertSame([], $this->userCards(0));
        $this->assertSame([], $this->wpdb->queries);
    }

    public function testCheckoutCardListOfACustomer()
    {
        $this->wpdb->rows = [['id' => '3', 'vendor' => 'visa', 'short_code' => '1111', 'token' => 'tok']];
        $GLOBALS['tpay_test_current_user_id'] = 7;

        $this->assertSame([3 => ['vendor' => 'visa', 'short_code' => '1111', 'token' => 'tok']], $this->userCards(null));
        $this->assertStringContainsString('user_id = 7', $this->wpdb->queries[0]);
        $this->assertSame([3 => ['vendor' => 'visa', 'short_code' => '1111', 'token' => 'tok']], $this->userCards(9));
        $this->assertStringContainsString('user_id = 9', $this->wpdb->queries[1]);
    }

    private function userCards($userId): array
    {
        $method = (new ReflectionClass(TpaySF::class))->getMethod('userCards');
        $method->setAccessible(true);

        return $method->invoke((new ReflectionClass(TpaySF::class))->newInstanceWithoutConstructor(), $userId);
    }
}

class CardFakeWpdb
{
    public $prefix = 'wp_';
    public $queries = [];
    public $inserts = [];
    public $updates = [];
    public $rows = [];
    public $row;
    public $var;

    public function prepare($query, ...$args)
    {
        return vsprintf(str_replace(['%i', '%s'], ['%s', "'%s'"], $query), $args);
    }

    public function get_results($sql, $output = null)
    {
        $this->queries[] = $sql;

        return $this->rows;
    }

    public function get_row($sql, $output = null)
    {
        $this->queries[] = $sql;

        return $this->row;
    }

    public function get_var($sql)
    {
        $this->queries[] = $sql;

        return $this->var;
    }

    public function insert($table, $data)
    {
        $this->inserts[] = ['table' => $table, 'data' => $data];

        return 1;
    }

    public function update($table, $data, $where)
    {
        $this->updates[] = ['data' => $data, 'where' => $where];

        return 1;
    }
}

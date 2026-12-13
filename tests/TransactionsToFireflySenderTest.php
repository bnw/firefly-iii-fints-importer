<?php

use App\Configuration;
use App\ConfigurationFactory;
use App\TransactionsToFireflySender;
use Fhp\Model\StatementOfAccount\Transaction;
use PHPUnit\Framework\TestCase;
use GrumpyDictator\FFIIIApiSupport\Request\GetAccountsRequest;
use GrumpyDictator\FFIIIApiSupport\Response\GetAccountsResponse;

final class TransactionsToFireflySenderTest extends TestCase
{
    private $valid_iban = 'DE75512108001245126199';
    private $invalid_iban = 'DE75512108001245126198';
    private $transfer_iban = 'AO81655475361786327281217';
    private $transfer_account_id = 19;
    private $firefly_account_id = 15;
    private $firefly_accounts;

    public function setUp(): void
    {
        $this->firefly_accounts = new GetAccountsResponse(array(
            0 => array(
                'id'            => 3,
                'attributes' => array(
                    'name'          => 'wallet',
                    'type'          => 'asset',
                    'iban'          => null,
                    'account_number'=> null,
                    'bic'           => null,
                    'current_balance' => '0',
                    'current_balance_date' => '2020-01-01T00:00:00+00:00',
                    'currency_code' => 'EUR',
                )),
            1 => array(
                'id'            => $this->firefly_account_id,
                'attributes' => array(
                    'name'          => 'test',
                    'type'          => 'asset',
                    'iban'          => 'DE93500105176891219573',
                    'account_number'=> '123456789',
                    'bic'           => 'BIC123',
                    'current_balance' => '0',
                    'current_balance_date' => '2020-01-01T00:00:00+00:00',
                    'currency_code' => 'EUR',
                )),
            2 => array(
                'id'            => $this->transfer_account_id,
                'attributes' => array(
                    'name'          => 'test',
                    'type'          => 'asset',
                    'iban'          => $this->transfer_iban,
                    'account_number'=> '123456789',
                    'bic'           => 'BIC123',
                    'current_balance' => '0',
                    'current_balance_date' => '2020-01-01T00:00:00+00:00',
                    'currency_code' => 'EUR',
                )),
        ));
    }

    public function test_get_iban()
    {
        $transaction = new Transaction;
        $transaction->setAccountNumber($this->valid_iban);
        $this->assertEquals($this->valid_iban, TransactionsToFireflySender::get_iban($transaction));
        $transaction->setAccountNumber($this->invalid_iban);
        $this->assertEquals(null, TransactionsToFireflySender::get_iban($transaction));
    }

    public function test_transaction_processing_credit()
    {
        $transaction = new Transaction;
        $transaction->setAccountNumber($this->valid_iban);
        $transaction->setCreditDebit(Transaction::CD_CREDIT);
        $transaction->setValutaDate(new DateTime('2020-06-01'));
        $transaction->setAmount(3.14);
        $transaction->setName('source_name');
        $transaction->setStructuredDescription(array('SVWZ' => 'description'));

        $expected = array(
            'apply_rules' => true,
            'error_if_duplicate_hash' => true,
            'transactions' => array(
                array(
                    'type' => 'deposit',
                    'date' => '2020-06-01',
                    'amount' => 3.14,
                    'description' => 'description',
                    'source_name' => 'source_name',
                    'source_iban' => $this->valid_iban,
                    'destination_id' => $this->firefly_account_id,
                )
            )
        );
        $actual   = TransactionsToFireflySender::transform_transaction_to_firefly_request_body(
            $transaction,
            $this->firefly_account_id, $this->firefly_accounts, "", ""
        );

        $this->assertEquals($expected, $actual);
    }

    public function test_transaction_processing_debit()
    {
        $transaction = new Transaction;
        $transaction->setAccountNumber($this->valid_iban);
        $transaction->setCreditDebit(Transaction::CD_DEBIT);
        $transaction->setValutaDate(new DateTime('2020-06-01'));
        $transaction->setAmount(3.14);
        $transaction->setName('destination_name');
        $transaction->setStructuredDescription(array('SVWZ' => 'description', 'ABWA' => 'bakery'));

        $expected = array(
            'apply_rules' => true,
            'error_if_duplicate_hash' => true,
            'transactions' => array(
                array(
                    'type' => 'withdrawal',
                    'date' => '2020-06-01',
                    'amount' => 3.14,
                    'description' => 'description',
                    'source_id' => $this->firefly_account_id,
                    'destination_name' => 'destination_name',
                    'destination_iban' => $this->valid_iban,
                    'notes' => 'bakery',
                )
            )
        );
        $actual   = TransactionsToFireflySender::transform_transaction_to_firefly_request_body(
            $transaction,
            $this->firefly_account_id, $this->firefly_accounts, "", ""
        );

        $this->assertEquals($expected, $actual);
    }

    public function test_transaction_processing_transfer_credit()
    {
        $transaction = new Transaction;
        $transaction->setAccountNumber($this->transfer_iban);
        $transaction->setCreditDebit(Transaction::CD_CREDIT);
        $transaction->setValutaDate(new DateTime('2020-06-01'));
        $transaction->setAmount(3.14);
        $transaction->setName('source_name');
        $transaction->setStructuredDescription(array('SVWZ' => 'description'));

        $expected = array(
            'apply_rules' => true,
            'error_if_duplicate_hash' => true,
            'transactions' => array(
                array(
                    'type' => 'transfer',
                    'date' => '2020-06-01',
                    'amount' => 3.14,
                    'description' => 'description',
                    'source_id' => $this->transfer_account_id,
                    'destination_id' => $this->firefly_account_id,
                )
            )
        );
        $actual   = TransactionsToFireflySender::transform_transaction_to_firefly_request_body(
            $transaction,
            $this->firefly_account_id, $this->firefly_accounts, "", ""
        );

        $this->assertEquals($expected, $actual);
    }

    public function test_transaction_processing_transfer_debit()
    {
        $transaction = new Transaction;
        $transaction->setAccountNumber($this->transfer_iban);
        $transaction->setCreditDebit(Transaction::CD_DEBIT);
        $transaction->setValutaDate(new DateTime('2020-06-01'));
        $transaction->setAmount(3.14);
        $transaction->setName('source_name');
        $transaction->setStructuredDescription(array('SVWZ' => 'description'));

        $expected = array(
            'apply_rules' => true,
            'error_if_duplicate_hash' => true,
            'transactions' => array(
                array(
                    'type' => 'transfer',
                    'date' => '2020-06-01',
                    'amount' => 3.14,
                    'description' => 'description',
                    'source_id' => $this->firefly_account_id,
                    'destination_id' => $this->transfer_account_id,
                )
            )
        );
        $actual   = TransactionsToFireflySender::transform_transaction_to_firefly_request_body(
            $transaction,
            $this->firefly_account_id, $this->firefly_accounts, "", ""
        );

        $this->assertEquals($expected, $actual);
    }

    public function test_transaction_processing_debit_regex()
    {
        $transaction = new Transaction;
        $transaction->setAccountNumber($this->valid_iban);
        $transaction->setCreditDebit(Transaction::CD_DEBIT);
        $transaction->setValutaDate(new DateTime('2020-06-01'));
        $transaction->setAmount(3.14);
        $transaction->setName('destination_name');
        $transaction->setStructuredDescription(array('SVWZ' => 'LASTSCHRIFT / BELASTUNGExample StoreKARTE 000000000KDN-REF 000000Ref. XXXX/0000', 'ABWA' => 'bakery'));

        $exp_regex_match = '/^(Übertrag \/ Überweisung|Lastschrift \/ Belastung)(.*)(END-TO-END-REF.*|Karte.*|KFN.*)(Ref\..*)$/mi';
        $exp_regex_replace = '$2 [$1 | $3 | $4]';

        // Test that loading the values from the config file works.
        $config_file_name = "test_example.json";
        file_put_contents($config_file_name, json_encode(array(
            "description_regex_match" => $exp_regex_match,
            "description_regex_replace" => $exp_regex_replace
        )));
        $configuration = @ConfigurationFactory::load_from_file($config_file_name);
        $this->assertEquals($exp_regex_match, $configuration->description_regex_match);
        $this->assertEquals($exp_regex_replace, $configuration->description_regex_replace);

        // Test that transform_transaction_to_firefly_request_body applies the regex
        $expected = array(
            'apply_rules' => true,
            'error_if_duplicate_hash' => true,
            'transactions' => array(
                array(
                    'type' => 'withdrawal',
                    'date' => '2020-06-01',
                    'amount' => 3.14,
                    'description' => 'Example Store [LASTSCHRIFT / BELASTUNG | KARTE 000000000KDN-REF 000000 | Ref. XXXX/0000]',
                    'source_id' => $this->firefly_account_id,
                    'destination_name' => 'destination_name',
                    'destination_iban' => $this->valid_iban,
                    'notes' => 'bakery',
                )
            )
        );
        $actual   = TransactionsToFireflySender::transform_transaction_to_firefly_request_body(
            $transaction,
            $this->firefly_account_id, $this->firefly_accounts, $configuration->description_regex_match, $configuration->description_regex_replace
        );

        $this->assertEquals($expected, $actual);
    }

    public function test_transaction_processing_debit_incorrect_regex()
    {
        $transaction = new Transaction;
        $transaction->setAccountNumber($this->valid_iban);
        $transaction->setCreditDebit(Transaction::CD_DEBIT);
        $transaction->setValutaDate(new DateTime('2020-06-01'));
        $transaction->setAmount(3.14);
        $transaction->setName('destination_name');
        $transaction->setStructuredDescription(array('SVWZ' => 'LASTSCHRIFT / BELASTUNGExample StoreKARTE 000000000KDN-REF 000000Ref. XXXX/0000', 'ABWA' => 'bakery'));

        $regex_match = '/^(Übertrag \/ Überweisung|Lastschrift \/ Belastung)(.*)(END-TO-END-REF.*|Karte.*|KFN.*)(Ref\..*)$'; // not a valid PHP regex, missing / at the end
        $regex_replace = '$2 [$1 | $3 | $4]';

        set_error_handler(function() { /* ignore errors */ }); // required to suppress E_WARNING from preg_replace and test for an exception being thrown
        $this->expectException(Exception::class);
        $actual   = TransactionsToFireflySender::transform_transaction_to_firefly_request_body(
            $transaction,
            $this->firefly_account_id, $this->firefly_accounts, $regex_match, $regex_replace
        );
        restore_error_handler();
    }

    public function test_liability_only_gets_withdrawals_and_deposits()
    {
        $cases = [
            [Transaction::CD_CREDIT, 'deposit', 'destination_id', 'source_name'],
            [Transaction::CD_DEBIT, 'withdrawal', 'source_id', 'destination_name'],
        ];
        foreach ($cases as [$creditDebit, $type, $liability_key, $counterparty_key]) {
            $transaction = new Transaction;
            // the IBAN of an own asset account must not turn this into a transfer
            $transaction->setAccountNumber($this->transfer_iban);
            $transaction->setCreditDebit($creditDebit);
            $transaction->setValutaDate(new DateTime('2020-06-01'));
            $transaction->setAmount(3.14);
            $transaction->setName('counterparty');
            $transaction->setStructuredDescription(array('SVWZ' => 'description'));

            $data = TransactionsToFireflySender::transform_transaction_to_firefly_request_body(
                $transaction, 159, $this->firefly_accounts, '', '', true
            )['transactions'][0];

            $this->assertEquals($type, $data['type']);
            $this->assertEquals(159, $data[$liability_key]);
            $this->assertEquals('counterparty', $data[$counterparty_key]);
            $this->assertArrayNotHasKey('source_iban', $data);
            $this->assertArrayNotHasKey('destination_iban', $data);
        }
    }
}

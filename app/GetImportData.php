<?php
namespace App\StepFunction;

use App\FinTsFactory;
use App\Logger;
use App\Step;
use App\TanHandler;
use Fhp\Protocol\UnexpectedResponseException;

function GetImportData()
{
    global $request, $session, $twig, $fin_ts, $accounts, $automate_without_js;

    $fin_ts = FinTsFactory::create_from_session($session);

    $accounts = unserialize($session->get('accounts'));
    $current_step = new Step($request->request->get("step", Step::STEP0_SETUP));

    // Determine which format to use
    // Use format detected during login, with exception-based fallback as backup
    $use_mt940_fallback = $session->get('use_mt940_format', false);
    if ($use_mt940_fallback) {
        $statement_format = 'mt940';
    } else {
        $statement_format = $session->get('statement_format', 'camt');
    }
    Logger::info("Using statement format: {$statement_format}");

    // Run the statement-fetch action, recovering from a stale FinTS dialog.
    //
    // Each PHP process resumes the bank session from a persisted instance
    // (FinTsFactory::create_from_session -> loadPersistedInstance). That
    // instance carries a dialog ID. If the server has since dropped that
    // dialog (idle timeout, a prior crash, etc.) the next message fails
    // with 9010 "Ungültige Dialogkennung" / 9800 "Dialog abgebrochen".
    // The FinTS library ships a dedicated remedy for exactly this:
    // forgetDialog() marks the session gone (keeping cached BPD/UPD) so the
    // next login() re-authenticates cheaply. We retry once after that.
    $run_soa_action = function () use ($fin_ts, $statement_format) {
        global $request, $accounts, $session;
        assert($request->request->has('bank_account'));
        assert($request->request->has('firefly_account'));
        assert($request->request->has('date_from'));
        assert($request->request->has('date_to'));
        $bank_account = $accounts[intval($request->request->get('bank_account'))];
        $from = new \DateTime($request->request->get('date_from'));
        $to = new \DateTime($request->request->get('date_to'));
        $session->set('firefly_account', $request->request->get('firefly_account'));

        if ($statement_format === 'mt940') {
            $get_statement = \Fhp\Action\GetStatementOfAccount::create($bank_account, $from, $to);
        } else {
            $get_statement = \Fhp\Action\GetStatementOfAccountXML::create($bank_account, $from, $to);
        }

        $fin_ts->execute($get_statement);
        return $get_statement;
    };

    $execute_soa_with_dialog_recovery = function () use ($fin_ts, $run_soa_action, $statement_format) {
        try {
            return $run_soa_action();
        } catch (\Fhp\Protocol\ServerException $e) {
            // 9010 (invalid dialog) / 9800 (aborted dialog) == the persisted
            // session is stale. Reset the dialog and re-login, then retry.
            $is_stale_dialog = $e->hasError(9010) || $e->hasError(9800)
                || strpos($e->getMessage(), '9010') !== false
                || strpos($e->getMessage(), '9800') !== false;
            if (!$is_stale_dialog) {
                throw $e;
            }
            Logger::info("Stale FinTS dialog (9010/9800) detected for soa-{$statement_format}; re-logging in and retrying");
            $fin_ts->forgetDialog();
            $fin_ts->login();
            return $run_soa_action();
        }
    };

    try {
        $soa_handler = new TanHandler(
            $execute_soa_with_dialog_recovery,
            'soa-' . $statement_format,
            $session,
            $twig,
            $fin_ts,
            $current_step,
            $request
        );

        if ($soa_handler->needs_tan()) {
            $soa_handler->pose_and_render_tan_challenge();
        } else {
            $next_step = Step::STEP5_RUN_IMPORT_BATCHED;
            $transactions = [];
            $finished_action = $soa_handler->get_finished_action();

            if ($statement_format === 'mt940') {
                Logger::info("Parsing MT940 format");
                /** @var \Fhp\Model\StatementOfAccount\StatementOfAccount $soa */
                $soa = $finished_action->getStatement();
                $transactions = \App\StatementOfAccountHelper::get_all_transactions($soa);
            } else {
                Logger::info("Parsing CAMT XML format");
                $camt_xml_array = $finished_action->getBookedXML();
                Logger::trace("CAMT XML raw data received from bank:" . print_r($camt_xml_array, true));

                Logger::trace("CAMT XML array count: " . count($camt_xml_array));
                if (!empty($camt_xml_array) && isset($camt_xml_array[0])) {
                    Logger::trace("First CAMT XML length: " . strlen($camt_xml_array[0]));
                }

                foreach ($camt_xml_array as $camt_xml) {
                    $camt_transactions = \App\StatementOfAccountHelper::parse_camt_xml($camt_xml);
                    $transactions = array_merge($transactions, $camt_transactions);
                }
            }

            // Handle empty results gracefully
            if (empty($transactions)) {
                $date_from = $request->request->get('date_from', 'unknown');
                $date_to = $request->request->get('date_to', 'unknown');
                Logger::info("No transactions found for date range: {$date_from} to {$date_to}");
            }

            // Compute credit/debit totals and sorted order in PHP (Twig's reduce/sort on
            // objects with nullables is unreliable). Pass plain values to the template.
            $total_credit = 0.0;
            $total_debit = 0.0;
            $sorted_transactions = $transactions;
            usort($sorted_transactions, function ($a, $b) {
                $da = $a->getValutaDate();
                $db = $b->getValutaDate();
                if ($da === null && $db === null) return 0;
                if ($da === null) return 1;   // null dates sort last
                if ($db === null) return -1;
                return $db <=> $da;             // newest first
            });
            foreach ($transactions as $tx) {
                $amt = $tx->getAmount() ?? 0.0;
                if ($tx->getCreditDebit() === $tx::CD_CREDIT) {
                    $total_credit += $amt;
                } else {
                    $total_debit += $amt;
                }
            }

            // Clear fallback flag on success
            $session->remove('use_mt940_format');

            $session->set('transactions_to_import', serialize($transactions));
            $session->set('num_transactions_processed', 0);
            $session->set('import_messages', serialize(array()));

            $fin_ts->close();

            if ($automate_without_js) {
                $session->set('persistedFints', $fin_ts->persist());
                return $next_step;
            }

            echo $twig->render(
                'show-transactions.twig',
                array(
                    'transactions' => $sorted_transactions,
                    'total_credit' => $total_credit,
                    'total_debit' => $total_debit,
                    'next_step' => $next_step,
                    'skip_transaction_review' => $session->get('skip_transaction_review'),
                    'step_group' => 3,
                )
            );
        }
    } catch (UnexpectedResponseException $e) {
        // Check if this is a "format not supported" error
        $message = $e->getMessage();
        Logger::debug("Caught UnexpectedResponseException: " . $message);

        if (strpos($message, 'HICAZS') !== false && !$use_mt940_fallback) {
            // CAMT not supported, try MT940
            Logger::info("CAMT XML (HICAZS) not supported by bank, falling back to MT940");
            $session->set('use_mt940_format', true);
            $session->set('persistedFints', $fin_ts->persist());
            return Step::STEP4_GET_IMPORT_DATA;
        } elseif (strpos($message, 'HIKAZS') !== false && $use_mt940_fallback) {
            // MT940 also not supported - show error
            Logger::error("Neither CAMT nor MT940 format is supported by this bank");
            $session->remove('use_mt940_format');
            echo $twig->render(
                'error.twig',
                array(
                    'error_header' => 'Statement Format Not Supported',
                    'error_message' => "Your bank does not support any statement format implemented in this application.\n\n" .
                                      "Tried formats:\n" .
                                      "- CAMT XML (HICAZS): Not supported\n" .
                                      "- MT940 (HIKAZS): Not supported\n\n" .
                                      "Please contact the developer if you believe this is an error."
                )
            );
            $fin_ts->close();
            $session->set('persistedFints', $fin_ts->persist());
            return Step::DONE;
        } else {
            // Different error, re-throw
            throw $e;
        }
    }

    $session->set('persistedFints', $fin_ts->persist());
    return Step::DONE;
}

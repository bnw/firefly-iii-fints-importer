<?php
namespace App\StepFunction;

use App\TransactionsToFireflySender;
use App\Step;
use Symfony\Component\HttpFoundation\Session\Session;

$num_transactions_to_import_at_once = 5;


function RunImport($transactions)
{
    global $session, $num_transactions_to_import_at_once;

    $sender = new TransactionsToFireflySender(
        $transactions,
        $session->get('firefly_url'),
        $session->get('firefly_access_token'),
        $session->get('firefly_account'),
        $session->get('description_regex_match', ""),
        $session->get('description_regex_replace', "")
    );
    $result = $sender->send_transactions();
    if (is_array($result)) {
        return $result;
    }
    return array();
}

function RunImportStep($transactions, $start_index)
{
    global $session, $num_transactions_to_import_at_once;
    
    $transactions_to_process_now = array_slice($transactions, $start_index, $num_transactions_to_import_at_once);
    $result = RunImport($transactions_to_process_now);
    return array($result, count($transactions_to_process_now));
}

function RunImportWithJS()
{
    global $session, $twig, $num_transactions_to_import_at_once;

    assert($session->has('transactions_to_import'));
    assert($session->has('num_transactions_processed'));
    assert($session->has('import_messages'));
    assert($session->has('firefly_account'));
    $transactions                = unserialize($session->get('transactions_to_import'));
    $num_transactions_processed  = $session->get('num_transactions_processed');
    $import_messages             = unserialize($session->get('import_messages'));
    if ($num_transactions_processed >= count($transactions)) {
        // Auto-update the active config file with the latest FinTS persistence
        // string so the next import starts faster (no re-login handshake).
        // The post-login persistence string is stored under 'persistedFints'
        // (set by Login/ChooseAccount/GetImportData); 'fints_persistence' is the
        // pre-login bootstrap value, so prefer persistedFints.
        $persist = $session->get('persistedFints', '') ?: $session->get('fints_persistence', '');
        $persistence_b64 = is_string($persist) && $persist !== '' ? base64_encode($persist) : '';
        // Target: the loaded config file if there is one, otherwise the
        // auto "last-used" preset so the fresh string is never lost.
        $active_config_path = $session->get('active_config_path', $session->get('active_config_path_stash', ''));
        $target_rel = $active_config_path !== ''
            ? $active_config_path
            : 'data/configurations/last-used.json';
        $config_updated = false;
        if ($persistence_b64 !== '') {
            $real = realpath(__DIR__ . '/../' . $target_rel);
            if ($real !== false && is_file($real)) {
                $cfg = json_decode(file_get_contents($real), true);
                if (is_array($cfg)) {
                    $cfg['bank_fints_persistence'] = $persistence_b64;
                    $json = json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . chr(10);
                    if (file_put_contents($real, $json) !== false) {
                        $config_updated = true;
                        error_log('Updated persistence in config: ' . $target_rel);
                    } else {
                        error_log('FAILED to write persistence to ' . $real);
                    }
                } else {
                    error_log('Config file ' . $target_rel . ' is not valid JSON');
                }
            } else {
                // Target file doesn't exist yet (e.g. last-used.json missing) —
                // create a minimal one so the persistence string is still stored.
                $target_abs = __DIR__ . '/../' . $target_rel;
                $dir = dirname($target_abs);
                if (!is_dir($dir)) {
                    @mkdir($dir, 0755, true);
                }
                $existing = is_file($target_abs) ? file_get_contents($target_abs) : '';
                $cfg = json_decode($existing, true);
                if (!is_array($cfg)) {
                    $cfg = [];
                }
                $cfg['bank_fints_persistence'] = $persistence_b64;
                $json = json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . chr(10);
                if (file_put_contents($target_abs, $json) !== false) {
                    $config_updated = true;
                    error_log('Wrote persistence to new/updated: ' . $target_rel);
                } else {
                    error_log('FAILED to write persistence to ' . $target_abs);
                }
            }
        }
        error_log('RunImportBatched: persistedFints len=' . (is_string($persist) ? strlen($persist) : 'null')
                 . ', target=' . $target_rel
                 . ', persistence_b64 len=' . strlen($persistence_b64)
                 . ', updated=' . ($config_updated ? 'yes' : 'no'));
        echo $twig->render(
            'done.twig',
            array(
                'import_messages' => $import_messages,
                'total_num_transactions' => count($transactions),
                'fints_persistence' => $persistence_b64,
                'config_updated' => $config_updated,
                'config_name' => basename($target_rel),
                'config_is_fallback' => ($target_rel === 'data/configurations/last-used.json'),
            )
        );
        $session->invalidate();
    } else {
        list($result,$transaction_processed_step_count) = RunImportStep($transactions, $num_transactions_processed);
        $num_transactions_processed += $transaction_processed_step_count;
        $import_messages = array_merge($import_messages, $result);

        $session->set('num_transactions_processed', $num_transactions_processed);
        $session->set('import_messages', serialize($import_messages));

        echo $twig->render(
            'import-progress-batched.twig',
            array(
                'num_transactions_processed' => $num_transactions_processed,
                'total_num_transactions' => count($transactions),
                'next_step' => Step::STEP5_RUN_IMPORT_BATCHED
            )
        );
    }
    return Step::DONE;
}

function RunImportWithoutJS()
{
    global $session, $twig;

    assert($session->has('transactions_to_import'));
    assert($session->has('firefly_account'));
    $transactions = unserialize($session->get('transactions_to_import'));

    if (empty($transactions)) {
        $import_messages = ['No transactions to import.'];
    } else {
        $import_messages = [];
        $num_transactions_processed = 0;
        
        while ($num_transactions_processed < count($transactions))
        {
            list($result,$transaction_processed_step_count) = RunImportStep($transactions, $num_transactions_processed);
            $num_transactions_processed += $transaction_processed_step_count;
            $import_messages = array_merge($import_messages, $result);
        }
    }
    echo $twig->render(
        'done.twig',
        array(
            'import_messages' => $import_messages,
            'total_num_transactions' => count($transactions)
        )
    );
    $session->invalidate();
    return Step::DONE;
}

function RunImportBatched()
{
    global $automate_without_js;

    if ($automate_without_js) {
        return RunImportWithoutJS();
    } else {
        return RunImportWithJS();
    }
}

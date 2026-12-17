<?php
namespace App\StepFunction;

use App\FinTsFactory;
use App\ConfigurationFactory;
use App\Step;
use App\Logger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;

function CollectData()
{
    global $request, $session, $twig, $automate_without_js;

    if ($request->request->get('data_collect_mode') == "createNewDataset") {
        // The setup form was submitted with all fields: collect them into the session
        // and let the user confirm the TAN device next.
        $session->invalidate();
        foreach ([
            'bank_username', 'bank_password', 'bank_url', 'bank_code',
            'bank_2fa', 'firefly_url', 'firefly_access_token',
            'skip_transaction_review', 'description_regex_match',
            'description_regex_replace', 'force_mt940', 'bank_2fa_device',
        ] as $key) {
            $value = $request->request->get($key);
            if ($key === 'skip_transaction_review' || $key === 'force_mt940') {
                $value = $value === '1' || $value === true;
            }
            if ($value !== null && $value !== '') {
                $session->set($key, $value);
            }
        }

        // Persist these settings to disk so the next import pre-fills them
        // (the session is cleared between runs, the JSON file is not).
        // If the user loaded a saved config via the "Load" button, track it so
        // the done-step can update its bank_fints_persistence automatically.
        $loadedPath = $request->request->get('loaded_config_path', '');
        if ($loadedPath !== '') {
            $session->set('active_config_path', $loadedPath);
            // Also stash it as a plain session flag that later invalidate()s
            // can re-restore, because the step forms don't carry the key.
            $session->set('active_config_path_stash', $loadedPath);
        } else {
            $session->remove('active_config_path');
            $session->remove('active_config_path_stash');
        }
        try {
            $last_used = new \App\Configuration();
            foreach ([
                'bank_username', 'bank_password', 'bank_url', 'bank_code',
                'bank_2fa', 'firefly_url', 'firefly_access_token',
                'description_regex_match', 'description_regex_replace',
                'bank_2fa_device',
            ] as $key) {
                $last_used->$key = $request->request->get($key, '');
            }
            $last_used->skip_transaction_review = $request->request->get('skip_transaction_review') === '1';
            $last_used->force_mt940 = $request->request->get('force_mt940') === '1';
            $last_used->bank_account_iban = null;
            $last_used->firefly_account_id = null;
            $last_used->choose_account_from = null;
            $last_used->choose_account_to = null;
            $savedPath = \App\ConfigurationFactory::save_last_used($last_used);
            if ($savedPath) {
                Logger::info("Persisted last-used settings to {$savedPath}");
            } else {
                Logger::error("Could not persist last-used configuration: no writable directory (data/ or app/configurations)");
            }
        } catch (\Throwable $e) {
            Logger::error("Could not persist last-used configuration: " . $e->getMessage());
        }

        $fin_ts = FinTsFactory::create_from_session($session);
        $tan_mode = FinTsFactory::get_tan_mode($fin_ts, $session);

        if ($tan_mode->needsTanMedium()) {
            $session->set('fints_persistence', $fin_ts->persist());
            echo $twig->render(
                'choose-2fa-device.twig',
                array(
                    'next_step' => Step::STEP2_LOGIN,
                    'devices' => $fin_ts->getTanMedia($tan_mode),
                    'auto_skip_form' => count($fin_ts->getTanMedia($tan_mode)) === 1,
                    'step_group' => 1,
                )
            );
            return Step::DONE;
        }

        $session->set('fints_persistence', $fin_ts->persist());
        if ($automate_without_js) {
            return Step::STEP2_LOGIN;
        }
        echo $twig->render(
            'skip-form.twig',
            array(
                'next_step' => Step::STEP2_LOGIN,
                'message' => "Your chosen TAN mode does not require you to pick a device.",
                'step_group' => 1,
            )
        );
        return Step::DONE;
    }

    // Load a configuration file into the session (and optionally confirm credentials).
    $session->invalidate();

    $filename = $request->request->get('data_collect_mode');
    if (!$filename || !str_ends_with($filename, '.json')) {
        $filename = 'data/configurations/' . basename($request->request->get('config', ''));
    }
    if (!is_file(__DIR__ . '/../' . $filename) && is_file(__DIR__ . '/../data/configurations/' . basename($filename))) {
        $filename = 'data/configurations/' . basename($filename);
    }

    // Remember which config file started this run so the done-step can update
    // its bank_fints_persistence automatically.
    $session->set('active_config_path', $filename);

    $configuration = ConfigurationFactory::load_from_file(__DIR__ . '/../' . $filename);

    // Allow the user to override credentials on this screen
    if ($request->request->has('bank_username')) {
        $configuration->bank_username = $request->request->get('bank_username');
    }
    if ($request->request->has('bank_password')) {
        $configuration->bank_password = $request->request->get('bank_password');
    }

    $activeConfigPath = $filename; // remember for the stash
    if ($configuration->bank_username === '' || $configuration->bank_password === '') {
        echo $twig->render(
            'collecting-data.twig',
            array(
                'next_step' => Step::STEP1_COLLECTING_DATA,
                'configuration' => $configuration,
                'data_collect_mode' => $filename,
                'active_config_path' => $filename,
                'step_group' => 0,
            )
        );
        return Step::DONE;
    }

    populate_session_from_configuration($session, $configuration);

    // Also persist the loaded config so it becomes the "last-used" preset for
    // the next import, regardless of which path (file or new form) started it.
    try {
        \App\ConfigurationFactory::save_last_used($configuration);
        Logger::info("Persisted last-used settings from config: " . basename($filename));
    } catch (\Throwable $e) {
        Logger::error("Could not persist last-used configuration: " . $e->getMessage());
    }

    $fin_ts = FinTsFactory::create_from_session($session);
    $tan_mode = FinTsFactory::get_tan_mode($fin_ts, $session);

    if ($tan_mode->needsTanMedium() && !$session->has('bank_2fa_device')) {
        $session->set('fints_persistence', $fin_ts->persist());
        $tan_devices = $fin_ts->getTanMedia($tan_mode);
        echo $twig->render(
            'choose-2fa-device.twig',
            array(
                'next_step' => Step::STEP2_LOGIN,
                'devices' => $tan_devices,
                'auto_skip_form' => count($tan_devices) == 1,
                'step_group' => 1,
            )
        );
        return Step::DONE;
    }

    $session->set('fints_persistence', $fin_ts->persist());
    if ($automate_without_js) {
        return Step::STEP2_LOGIN;
    }

    $message = "Your chosen TAN mode does not require you to choose a device.";
    if ($tan_mode->needsTanMedium()) {
        $message = "Your chosen TAN device is '" . $session->get("bank_2fa_device") . "'.";
    }
    echo $twig->render(
        'skip-form.twig',
        array(
            'next_step' => Step::STEP2_LOGIN,
            'message' => $message,
            'step_group' => 1,
        )
    );
    return Step::DONE;
}

function populate_session_from_configuration(Session $session, object $configuration): void
{
    $session->set('bank_username', $configuration->bank_username);
    $session->set('bank_password', $configuration->bank_password);
    $session->set('bank_url', $configuration->bank_url);
    $session->set('bank_code', $configuration->bank_code);
    $session->set('bank_2fa', $configuration->bank_2fa);
    if ($configuration->bank_2fa_device) {
        $session->set('bank_2fa_device', $configuration->bank_2fa_device);
    }
    if ($configuration->bank_fints_persistence) {
        $session->set('fints_persistence', $configuration->bank_fints_persistence);
    }
    $session->set('firefly_url', $configuration->firefly_url);
    $session->set('firefly_access_token', $configuration->firefly_access_token);
    $session->set('skip_transaction_review', $configuration->skip_transaction_review);
    $session->set('bank_account_iban', $configuration->bank_account_iban);
    $session->set('firefly_account_id', $configuration->firefly_account_id);
    $session->set('choose_account_from', $configuration->choose_account_from);
    $session->set('choose_account_to', $configuration->choose_account_to);
    $session->set('description_regex_match', $configuration->description_regex_match);
    $session->set('description_regex_replace', $configuration->description_regex_replace);
    $session->set('force_mt940', $configuration->force_mt940);
}

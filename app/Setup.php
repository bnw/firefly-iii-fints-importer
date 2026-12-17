<?php
namespace App\StepFunction;

use App\Step;

function Setup()
{
    global $twig, $automate_without_js, $request;

    $requested_config_file = '';

    if (isset($_GET['config'])) {
        $filename = basename($_GET['config']);
        $requested_config_file = 'data/configurations/' . $filename;
        if (!file_exists(__DIR__ . '/../../data/configurations/' . $filename)) {
            echo $twig->render(
                'error.twig',
                array(
                    'error_header' => 'Could not find the configuration',
                    'error_message' => "The configuration '{$filename}' could not be found in 'data/configurations/'.",
                    'step_group' => 0
                )
            );
            return;
        }

        if ($automate_without_js) {
            $request->request->set('data_collect_mode', $requested_config_file);
            return Step::STEP1_COLLECTING_DATA;
        }

        // Load the requested config into the form (edit + run from here)
        $config = json_decode(file_get_contents(__DIR__ . '/../../data/configurations/' . $filename), true);
        echo $twig->render(
            'collecting-data.twig',
            array(
                'next_step' => Step::STEP1p5_CHOOSE_2FA_DEVICE,
                'data_collect_mode' => 'createNewDataset',
                'configuration' => (object) $config,
                'step_group' => 0
            )
        );
        return Step::DONE;
    }

    $files = [];
    foreach (['data/configurations', 'app/configurations'] as $dir) {
        $abs = __DIR__ . '/../../' . $dir;
        if (is_dir($abs)) {
            foreach (scandir($abs) as $file) {
                // Skip the auto-generated last-used.json — it's not a named config
                if ($file === 'last-used.json') continue;
                if ($file !== '.' && $file !== '..' && str_ends_with($file, '.json')) {
                    $files[] = $dir . '/' . $file;
                }
            }
        }
    }

    // Pre-fill the "new configuration" form with the last-used settings so
    // they survive across imports (CollectData saves them each run).
    $last_used_json = null;
    foreach (['data/configurations/last-used.json', 'app/configurations/last-used.json'] as $rel) {
        $path = __DIR__ . '/../../' . $rel;
        if (file_exists($path)) {
            $last_used_json = json_decode(file_get_contents($path), true);
            break;
        }
    }

    echo $twig->render(
        'setup.twig',
        array(
            'files' => $files,
            'last_used' => (object)($last_used_json ?: []),
            'step_group' => 0
        )
    );

    return Step::DONE;
}

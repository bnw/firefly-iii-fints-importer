<?php


namespace App;

class Configuration {
    public $bank_username;
    public $bank_password;
    public $bank_url;
    public $bank_code;
    public $bank_2fa;
    public $bank_2fa_device;
    public $bank_fints_persistence;
    public $firefly_url;
    public $firefly_access_token;
    public $skip_transaction_review;
    public $bank_account_iban;
    public $firefly_account_id;
    public $choose_account_from;
    public $choose_account_to;
    public $description_regex_match;
    public $description_regex_replace;
    public $force_mt940;
}

class ConfigurationFactory
{
    static function load_from_file($fileName)
    {
        $jsonFileContent = file_get_contents($fileName);
        $contentArray = json_decode($jsonFileContent, true);

        $configuration = new Configuration();
        $configuration->bank_username           = $contentArray["bank_username"];
        $configuration->bank_password           = $contentArray["bank_password"];
        $configuration->bank_url                = $contentArray["bank_url"];
        $configuration->bank_code               = $contentArray["bank_code"];
        $configuration->bank_2fa                = $contentArray["bank_2fa"];
        $configuration->bank_2fa_device         = @$contentArray["bank_2fa_device"];
        if (isset($contentArray["bank_fints_persistence"]) && $contentArray["bank_fints_persistence"] != '') {
            $configuration->bank_fints_persistence = base64_decode($contentArray["bank_fints_persistence"]);
        }
        $configuration->firefly_url             = $contentArray["firefly_url"];
        $configuration->firefly_access_token    = $contentArray["firefly_access_token"];
        $configuration->skip_transaction_review = filter_var($contentArray["skip_transaction_review"], FILTER_VALIDATE_BOOLEAN);
        if (isset($contentArray["choose_account_automation"])) {
            $configuration->bank_account_iban       = $contentArray["choose_account_automation"]["bank_account_iban"];
            $configuration->firefly_account_id      = $contentArray["choose_account_automation"]["firefly_account_id"];
            $configuration->choose_account_from     = $contentArray["choose_account_automation"]["from"];
            $configuration->choose_account_to       = $contentArray["choose_account_automation"]["to"];
        } else {
            $configuration->bank_account_iban = NULL;
            $configuration->firefly_account_id = NULL;
            $configuration->choose_account_from = NULL;
            $configuration->choose_account_to   = NULL;
        }
        $configuration->description_regex_match   = $contentArray["description_regex_match"];
        $configuration->description_regex_replace = $contentArray["description_regex_replace"];
        $configuration->force_mt940               = filter_var($contentArray["force_mt940"] ?? false, FILTER_VALIDATE_BOOLEAN);

        return $configuration;
    }

    /**
     * Persist a Configuration to a JSON file so it survives session invalidation.
     * Writes data/configurations/last-used.json (falling back to
     * app/configurations/last-used.json if data/ is not writable). Returns the
     * absolute path it wrote to, or null on failure.
     */
    static function save_last_used(Configuration $configuration): ?string
    {
        $data = [
            'bank_username'           => (string)($configuration->bank_username ?? ''),
            'bank_password'           => (string)($configuration->bank_password ?? ''),
            'bank_url'                => (string)($configuration->bank_url ?? ''),
            'bank_code'               => (string)($configuration->bank_code ?? ''),
            'bank_2fa'                => (string)($configuration->bank_2fa ?? ''),
            'bank_2fa_device'         => (string)($configuration->bank_2fa_device ?? ''),
            'bank_fints_persistence'  => $configuration->bank_fints_persistence
                ? base64_encode($configuration->bank_fints_persistence) : '',
            'firefly_url'             => (string)($configuration->firefly_url ?? ''),
            'firefly_access_token'    => (string)($configuration->firefly_access_token ?? ''),
            'skip_transaction_review' => (bool)$configuration->skip_transaction_review,
            'force_mt940'             => (bool)$configuration->force_mt940,
            'description_regex_match'   => (string)($configuration->description_regex_match ?? ''),
            'description_regex_replace' => (string)($configuration->description_regex_replace ?? ''),
            'choose_account_automation' => [
                'bank_account_iban' => (string)($configuration->bank_account_iban ?? ''),
                'firefly_account_id' => (string)($configuration->firefly_account_id ?? ''),
                'from' => $configuration->choose_account_from,
                'to'   => $configuration->choose_account_to,
            ],
        ];
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

        // Write to data/configurations (the host bind-mount, persists on host) AND
        // app/configurations (image dir, always www-data-writable inside the
        // container). Writing to both guarantees at least one succeeds: even if the
        // host mount is root-owned and unwritable, app/configurations works.
        $written_to = [];
        foreach (['data/configurations', 'app/configurations'] as $rel) {
            $dir = __DIR__ . '/../../' . $rel;
            if (!is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
            if (is_dir($dir) && is_writable($dir)) {
                $path = $dir . '/last-used.json';
                if (@file_put_contents($path, $json) !== false) {
                    $written_to[] = $path;
                } else {
                    error_log('save_last_used: file_put_contents FAILED for ' . $path);
                }
            } else {
                error_log('save_last_used: dir not writable or missing: ' . $dir . ' (is_dir=' . (is_dir($dir) ? 'Y' : 'N') . ', is_writable=' . (is_writable($dir) ? 'Y' : 'N') . ')');
            }
        }
        error_log('last-used.json written to: ' . implode(', ', $written_to ?: ['NONE - all unwritable']));
        return $written_to[0] ?? null;
    }
}

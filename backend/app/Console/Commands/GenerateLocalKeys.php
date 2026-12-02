<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Encryption\Encrypter;

/**
 * Fills APP_KEY and the Reverb app id/key/secret in .env when they are blank.
 * Existing values are never replaced (rotating APP_KEY would make stored tokens unreadable).
 */
class GenerateLocalKeys extends Command
{
    protected $signature = 'lab:generate-reverb-keys';

    protected $description = 'Generate missing APP_KEY and Reverb credentials in .env (never overwrites)';

    public function handle(): int
    {
        $path = base_path('.env');

        if (! is_file($path)) {
            $this->error('.env not found. Copy .env.example first.');

            return self::FAILURE;
        }

        $env = (string) file_get_contents($path);
        $values = [
            'APP_KEY' => 'base64:'.base64_encode(Encrypter::generateKey(config('app.cipher'))),
            'REVERB_APP_ID' => (string) random_int(100000, 999999),
            'REVERB_APP_KEY' => bin2hex(random_bytes(10)),
            'REVERB_APP_SECRET' => bin2hex(random_bytes(20)),
        ];

        foreach ($values as $name => $value) {
            if (preg_match("/^{$name}=(.*)$/m", $env, $match) && trim($match[1]) !== '') {
                $this->line("{$name} already set — kept.");

                continue;
            }

            $env = preg_match("/^{$name}=.*$/m", $env)
                ? preg_replace("/^{$name}=.*$/m", "{$name}={$value}", $env)
                : rtrim($env).PHP_EOL."{$name}={$value}".PHP_EOL;
            $this->info("{$name} generated.");
        }

        file_put_contents($path, $env);

        return self::SUCCESS;
    }
}

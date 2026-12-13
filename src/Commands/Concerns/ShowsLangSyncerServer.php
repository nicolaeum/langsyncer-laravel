<?php

namespace Headwires\TranslatorClient\Commands\Concerns;

/**
 * Tells the user which LangSyncer server a command talks to, and warns when
 * nobody chose it: an app installed without CLI_TRANSLATOR_API_URL or
 * CLI_TRANSLATOR_CDN_URL silently talks to production.
 */
trait ShowsLangSyncerServer
{
    protected function showApiServer(string $label = 'Connecting to'): void
    {
        $this->showServer(
            label: $label,
            url: (string) config('translator-internal.api_url'),
            configured: (bool) config('translator-internal.api_url_configured'),
            variable: 'CLI_TRANSLATOR_API_URL',
        );
    }

    protected function showCdnServer(string $label = 'Connecting to'): void
    {
        $this->showServer(
            label: $label,
            url: (string) config('translator-internal.cdn_url'),
            configured: (bool) config('translator-internal.cdn_url_configured'),
            variable: 'CLI_TRANSLATOR_CDN_URL',
        );
    }

    private function showServer(string $label, string $url, bool $configured, string $variable): void
    {
        $this->line("{$label} <fg=cyan>{$url}</>");

        if (! $configured) {
            $this->warn("{$variable} is not set in .env, so the production default ({$url}) is used. Set it to choose the server explicitly.");
        }
    }
}

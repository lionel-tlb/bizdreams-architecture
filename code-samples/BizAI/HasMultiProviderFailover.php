<?php

namespace App\Ai\Concerns;

trait HasMultiProviderFailover
{
    /**
     * Get the configured providers and models for automatic failover.
     *
     * @return array<string, string|null>
     */
    public function provider(): array
    {
        $providers = [];

        // Prioritize Groq if available (blazing-fast ~0.3s response, zero network timeouts)
        if (config('ai.providers.groq.key')) {
            $providers['groq'] = config('ai.providers.groq.models.text.default', 'openai/gpt-oss-120b');
        }

        if (config('ai.providers.gemini.key')) {
            $providers['gemini'] = config('ai.providers.gemini.models.text.default', 'gemini-3.6-flash');
        }

        return ! empty($providers) ? $providers : ['groq' => 'openai/gpt-oss-120b'];
    }
}

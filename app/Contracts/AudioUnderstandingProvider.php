<?php

namespace App\Contracts;

use App\DTO\AiProviderResult;

interface AudioUnderstandingProvider
{
    /**
     * The context holds untrusted owner input and server measurements that focus the listening.
     *
     * @param  array{vehicle?: array|null, ownerReport?: array, acousticAnalysis?: array|null}  $context
     */
    public function understand(string $disk, string $path, string $mimeType, string $safetyIdentifier, array $context = []): AiProviderResult;
}

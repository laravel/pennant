<?php

namespace Laravel\Pennant\Contracts;

interface FeatureScopeCascadeable
{
    /**
     * Retrieve the broader scopes to check before this scope, broadest first.
     *
     * @return array<int, mixed>
     */
    public function featureScopeCascade(): array;
}

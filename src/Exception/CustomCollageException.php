<?php

namespace Photobooth\Exception;

final class CustomCollageException extends \RuntimeException
{
    private array $context;

    public function __construct(string $translationKey, array $context = [])
    {
        parent::__construct($translationKey);
        $this->context = $context;
    }

    public function getTranslationKey(): string
    {
        return $this->getMessage();
    }

    public function getContext(): array
    {
        return $this->context;
    }
}

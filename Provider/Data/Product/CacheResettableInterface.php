<?php

declare(strict_types=1);

namespace MageSuite\GoogleStructuredData\Provider\Data\Product;

interface CacheResettableInterface
{
    public function resetCache(): void;
}

<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Support;

/** A loadable trait with a private method, for the override classification tests. */
trait HasPrivateSlugSource
{
    public function slug(): string
    {
        return $this->slugSource();
    }

    private function slugSource(): string
    {
        return 'title';
    }
}

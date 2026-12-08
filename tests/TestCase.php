<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // `public/build` est ignoré par Git : sur un checkout propre (CI), le
        // manifeste Vite n'existe pas et toute vue utilisant @vite échouait.
        // Les tests ne doivent pas dépendre d'assets compilés.
        $this->withoutVite();
    }
}

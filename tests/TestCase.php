<?php

namespace Tests;

use LaravelZero\Framework\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Laravel Zero keeps the environment config/app.php names, even in
     * tests. Under "testing", commands turn prompts into questions that
     * expectsQuestion() can answer, as in any Laravel application.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->app['env'] = 'testing';
    }
}

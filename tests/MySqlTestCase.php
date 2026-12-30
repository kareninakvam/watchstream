<?php

namespace Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;

abstract class MySqlTestCase extends IsolatedMySqlTestCase
{
    use RefreshDatabase;
}

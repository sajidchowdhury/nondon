<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

/**
 * Base test case for REAL PostgreSQL concurrency tests (Session 3.12.2).
 *
 * RefreshDatabase is deliberately NOT used here. RefreshDatabase wraps every
 * test in an outer transaction on the DEFAULT connection, which would make
 * seeded fixture rows invisible to the SECOND database connection that these
 * tests require: a competing writer must operate on COMMITTED state through
 * its own PDO session for the row-level contention to be genuine.
 *
 * Instead, tests using this case seed real committed data in beforeEach and
 * truncate all tables in afterEach (see TransferConcurrencyTest.php).
 */
abstract class ConcurrencyTestCase extends BaseTestCase
{
    //
}

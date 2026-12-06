<?php

namespace App\Services\Demo;

use RuntimeException;

/** The demo purge reached a real record: the registered demo record is kept. */
class DemoPurgeBlocked extends RuntimeException {}

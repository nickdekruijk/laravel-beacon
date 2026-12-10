<?php

namespace NickDeKruijk\Beacon;

use RuntimeException;

/**
 * Reported, not thrown, when /up finds a job that nobody picks up. The site itself works, so
 * /up stays a 200: a monitor must not call it an outage.
 */
class QueueWaiting extends RuntimeException {}

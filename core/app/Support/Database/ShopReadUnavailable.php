<?php

namespace App\Support\Database;

use RuntimeException;

/** A shop read that could not be answered now: its time limit passed, or the one builder of an entry is still at work. */
final class ShopReadUnavailable extends RuntimeException {}

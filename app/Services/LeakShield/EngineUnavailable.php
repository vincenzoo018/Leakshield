<?php

namespace App\Services\LeakShield;

use RuntimeException;

/** The detection engine could not run (Python, Presidio or the spaCy model is missing, or it timed out). */
class EngineUnavailable extends RuntimeException {}

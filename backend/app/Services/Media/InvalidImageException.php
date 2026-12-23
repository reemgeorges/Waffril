<?php

namespace App\Services\Media;

use RuntimeException;

/** WAFFRLI (2026-12-23) — an upload that claims to be an image but cannot be safely processed. */
class InvalidImageException extends RuntimeException {}

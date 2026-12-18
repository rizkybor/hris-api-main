<?php

namespace App\Services\Social;

use RuntimeException;

/**
 * Meta's API call limit was hit (error codes 4, 17, 32, 613). Temporary:
 * the publish job waits and carries on instead of failing the post.
 */
class MetaRateLimitedException extends RuntimeException {}

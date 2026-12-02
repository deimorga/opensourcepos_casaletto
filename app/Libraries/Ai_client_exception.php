<?php

namespace App\Libraries;

use RuntimeException;

/**
 * The model could not be reached or refused the call: network, authentication, timeout.
 *
 * The message is already redacted -- it can be stored and logged, and no key ever travels in it.
 */
class Ai_client_exception extends RuntimeException
{
}

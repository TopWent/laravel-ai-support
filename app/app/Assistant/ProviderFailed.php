<?php

namespace App\Assistant;

use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Exceptions\FailoverableException;

class ProviderFailed extends AiException implements FailoverableException {}

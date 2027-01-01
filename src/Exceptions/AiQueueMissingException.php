<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Exceptions;

use RuntimeException;

/** AI work needs a queue, and jobs on this site run inside the request. The message is shown to the person who asked. */
final class AiQueueMissingException extends RuntimeException {}

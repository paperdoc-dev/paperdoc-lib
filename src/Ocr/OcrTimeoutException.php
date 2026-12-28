<?php

declare(strict_types=1);

namespace Paperdoc\Ocr;

use Paperdoc\Exceptions\PaperdocException;

/**
 * The OCR engine was stopped because it exceeded its time limit.
 */
class OcrTimeoutException extends PaperdocException
{
}

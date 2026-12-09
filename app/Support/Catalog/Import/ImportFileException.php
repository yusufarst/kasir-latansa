<?php

namespace App\Support\Catalog\Import;

use RuntimeException;

/** A problem with the whole file (type, size, rows, columns), shown beside the file picker. */
final class ImportFileException extends RuntimeException {}

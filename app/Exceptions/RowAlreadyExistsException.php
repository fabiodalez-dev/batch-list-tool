<?php

declare(strict_types=1);

namespace App\Exceptions;

use Filament\Actions\Imports\Exceptions\RowImportFailedException;
use Illuminate\Database\Eloquent\Model;

/** The row names a record that exists, and the operator chose to skip those. */
class RowAlreadyExistsException extends RowImportFailedException
{
    public function __construct(public readonly Model $record)
    {
        parent::__construct('Skipped — row already exists (skip duplicates enabled).');
    }
}

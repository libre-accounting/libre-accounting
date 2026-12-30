<?php

namespace App\Providers;

use App\Http\Controllers\Portal\PaypalStandard;
use App\Interfaces\Utility\DocumentNumber as DocumentNumberInterface;
use App\Interfaces\Utility\TransactionNumber as TransactionNumberInterface;
use App\Utilities\ChunkReader;
use App\Utilities\DocumentNumber;
use App\Utilities\TransactionNumber;
use Illuminate\Support\ServiceProvider;
use Maatwebsite\Excel\ChunkReader as BaseChunkReader;
use Modules\PaypalStandard\Http\Controllers\Payment as BasePaypalStandard;

class Binding extends ServiceProvider
{
    /**
     * All container bindings that should be registered.
     *
     * @var array
     */
    public array $bindings = [
        DocumentNumberInterface::class => DocumentNumber::class,
        TransactionNumberInterface::class => TransactionNumber::class,
        BaseChunkReader::class => ChunkReader::class,
        BasePaypalStandard::class => PaypalStandard::class,
    ];
}

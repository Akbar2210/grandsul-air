<?php

namespace App\Jobs;

use App\Services\BatchProcessing\BatchTagihanService;
use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ProcessBatchTagihanChunkJob implements ShouldQueue
{
    use Batchable, Queueable;

    /**
     * @param  array<int, int>  $bacaanIds
     */
    public function __construct(
        public string $periode,
        public array $bacaanIds,
    ) {}

    /**
     * Proses satu chunk bacaan meter menjadi tagihan secara idempoten.
     */
    public function handle(BatchTagihanService $batchTagihanService): void
    {
        if ($this->batch()?->cancelled()) {
            return;
        }

        $batchTagihanService->processBacaanChunk($this->periode, $this->bacaanIds);
    }
}

<?php

namespace App\Console\Commands;

use App\Models\Visitor;
use Illuminate\Console\Command;

class PruneVisitors extends Command
{
    protected $signature = 'visitors:prune {--days=90 : Simpan data pengunjung selama N hari}';

    protected $description = 'Hapus data pengunjung yang lebih lama dari batas hari yang ditentukan';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));

        $deleted = Visitor::where('created_at', '<', now()->subDays($days))->delete();

        $this->info("Dihapus {$deleted} data pengunjung lebih lama dari {$days} hari.");

        return self::SUCCESS;
    }
}

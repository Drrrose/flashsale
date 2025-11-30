<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

use App\Models\Hold;
use App\Enums\HoldStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;

class ExpireHolds extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'holds:expire';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Expire old holds and release stock';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        Hold::where('status', HoldStatus::Active)
            ->where('expires_at', '<', now())
            ->chunk(100, function ($holds) {
                foreach ($holds as $hold) {
                    try {
                        DB::transaction(function () use ($hold) {
                            // Re-check status inside transaction with lock
                            $hold = Hold::where('id', $hold->id)->lockForUpdate()->first();
                            if ($hold->status !== HoldStatus::Active) {
                                return;
                            }

                            $hold->status = HoldStatus::Expired;
                            $hold->save();

                            DB::update("UPDATE products SET stock = stock + ? WHERE id = ?", [$hold->qty, $hold->product_id]);
                            Cache::forget("product_stock_{$hold->product_id}");
                            
                            $this->info("Expired hold {$hold->id}");
                        });
                    } catch (\Exception $e) {
                        $this->error("Failed to expire hold {$hold->id}: " . $e->getMessage());
                    }
                }
            });
    }
}

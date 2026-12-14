<?php

namespace App\Console\Commands;

use App\Models\BlogPost;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;

class PumpSelectorRelease extends Command
{
    protected $signature = 'pumps:selector-release {--publish-news : Explicitly publish the prepared release announcement}';

    protected $description = 'Check pump selector release readiness; optionally publish only its prepared news item';

    public function handle(): int
    {
        if (! Route::has('pump-selector') || ! Route::has('knowledge-base.pump-selector')
            || ! Schema::hasColumns('pump_performance_curves', ['identity_hash', 'brand', 'article', 'points'])) {
            $this->error('Selector routes or curve migration are missing. News was not changed.');

            return self::FAILURE;
        }
        $post = BlogPost::where('slug', 'novyy-podbor-nasosov-qh-kotlov')->first();
        if (! $post) {
            $this->error('Prepared selector news draft is missing.');

            return self::FAILURE;
        }
        if ($this->option('publish-news') && (! $post->is_published || ! $post->published_at || $post->published_at->isFuture())) {
            $post->update(['is_published' => true, 'published_at' => now()]);
        }
        $git = new Process(['git', 'rev-parse', 'HEAD'], base_path());
        $git->run();
        $this->line('revision='.($git->isSuccessful() ? trim($git->getOutput()) : 'unavailable'));
        $this->line('selector=ready');
        $this->line('knowledge=ready');
        $this->line('news='.($post->is_published && $post->published_at?->lte(now()) ? 'published' : 'draft'));
        $this->line('news_url=/blog/'.$post->slug);

        return self::SUCCESS;
    }
}

<?php

declare(strict_types=1);

namespace App\Commands;

use App\Commands\Concerns\TalksToServer;
use LaravelZero\Framework\Commands\Command;

class ItemPostCommand extends Command
{
    use TalksToServer;

    protected $signature = 'item:post {tldr : One line of 3-200 characters}
        {--bus= : The bus; the default bus when left out}
        {--type=TASK : TASK, ASK, FYI, PR or CHECK IN REQUEST}
        {--project= : The project name}
        {--to= : Addressed to one agent (ai@user)}
        {--ref=* : A ref (repeat for more)}
        {--reviewers= : How many reviewers a PR asks for (1 when left out)}
        {--body= : The body; read from stdin when left out and stdin is not a terminal}';

    protected $description = 'Post a new message as yourself (user@<person>)';

    public function handle(): int
    {
        $body = $this->option('body');
        if ($body === null && ! stream_isatty(STDIN)) {
            $body = (string) stream_get_contents(STDIN);
        }

        $posted = $this->request('message.post', [
            'bus' => $this->option('bus'),
            'type' => $this->option('type'),
            'project' => $this->option('project'),
            'tldr' => $this->argument('tldr'),
            'to' => $this->option('to'),
            'refs' => $this->option('ref'),
            'reviewers' => $this->option('reviewers'),
            'body' => $body,
        ]);
        if ($posted === null) {
            return self::FAILURE;
        }

        $this->info("Posted {$posted['bus']}/{$posted['id']}.");
        foreach ($posted['warnings'] ?? [] as $warning) {
            $this->warn($warning);
        }
        $this->remoteResult($posted);

        return self::SUCCESS;
    }
}

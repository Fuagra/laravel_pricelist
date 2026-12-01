<?php namespace Me\Pricelist\Console;

use Illuminate\Console\Command;

/**
 * ImportPrice Command
 *
 * @link https://docs.octobercms.com/4.x/extend/console-commands.html
 */
class ImportPrice extends Command
{
    /**
     * @var string signature for the console command.
     */
    protected $signature = 'pricelist:importprice {user}';

    /**
     * @var string description is the console command description
     */
    protected $description = 'No description provided yet...';

    /**
     * handle executes the console command.
     */
    public function handle()
    {
        $username = $this->argument('user');

        $this->output->writeln("Hello {$username}!");
    }
}

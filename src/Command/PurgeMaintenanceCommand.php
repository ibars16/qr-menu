<?php

namespace App\Command;

use App\Service\Maintenance\MaintenancePurger;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Daily cleanup of what only ever grows — see MaintenancePurger for what
 * goes, after how long, and what is never touched.
 *
 * Safe by default like app:logos:clean-orphans: without --force it only
 * counts (rows, files, MB per section); --dry-run always wins over --force.
 * The cron (deploy/crontab) runs it with --force.
 */
#[AsCommand(
    name: 'app:maintenance:purge',
    description: 'Counts (or, with --force, deletes) old menu imports and their photos, dish views, Smart Waiter logs, translation AI usage months and AI photo drafts.',
)]
final class PurgeMaintenanceCommand extends Command
{
    public function __construct(private readonly MaintenancePurger $purger)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('force', null, InputOption::VALUE_NONE, 'Actually delete (without this, only counts)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only count, delete nothing (the default; always overrides --force)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $force = (bool) $input->getOption('force') && !$input->getOption('dry-run');

        try {
            $sections = $this->purger->run($force);
        } catch (\Throwable $e) {
            $io->error('La purga se ha parado: ' . $e->getMessage());

            return Command::FAILURE;
        }

        $rows = [];
        $errors = [];
        foreach ($sections as $section) {
            $rows[] = [
                $section->label,
                $section->criterion,
                $section->summary,
                $this->mb($section->diskBytes),
                $this->mb($section->dbBytes),
                $section->listOnly ? '—' : ($force ? (string) $section->deleted : 'simulación'),
            ];
            foreach ($section->errors as $error) {
                $errors[] = $section->label . ': ' . $error;
            }
        }

        $io->writeln(sprintf('%s · %s', (new \DateTimeImmutable())->format('Y-m-d H:i:s'), $force ? 'BORRANDO' : 'SIMULACIÓN'));
        $io->table(['Apartado', 'Criterio', 'Encontrado', 'MB disco', 'MB BD (≈)', 'Borrado'], $rows);

        foreach ($errors as $error) {
            $io->writeln('  <error>No se pudo borrar: ' . $error . '</error>');
        }
        if ($errors !== []) {
            return Command::FAILURE;
        }
        if (!$force) {
            $io->note('Simulación: no se ha borrado nada. Con --force se borra.');
        }

        return Command::SUCCESS;
    }

    private function mb(int $bytes): string
    {
        return number_format($bytes / (1024 * 1024), 2, ',', '.');
    }
}

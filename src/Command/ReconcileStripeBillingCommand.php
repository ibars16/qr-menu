<?php

namespace App\Command;

use App\Service\Billing\StripeBilling;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Daily: a card renewal Stripe charged but whose invoice.paid webhook never
 * arrived is applied anyway, so a customer who paid isn't left paused
 * (StripeBilling::reconcile()). Only customers whose renewal is overdue
 * are asked to Stripe — usually none. Safe to run by hand and again.
 *
 * Runs before app:resellers:sync-billing (a reseller that paid mustn't get
 * its restaurants' payments paused) and app:billing:send-notices (no
 * "tu carta está pausada" to someone who paid): deploy/crontab.
 */
#[AsCommand(
    name: 'app:billing:reconcile',
    description: 'Applies card renewals paid in Stripe whose invoice.paid webhook never arrived.',
)]
class ReconcileStripeBillingCommand extends Command
{
    public function __construct(
        private readonly StripeBilling $billing,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $result = $this->billing->reconcile();

        foreach ($result['fixed'] as $name) {
            $output->writeln($name . ': pago aplicado');
        }
        foreach ($result['failed'] as $name) {
            $output->writeln($name . ': ERROR');
        }
        $output->writeln(sprintf(
            'Revisados %d. %s',
            $result['checked'],
            $result['failed'] !== [] ? sprintf('Terminado con %d errores (ver el log).', count($result['failed'])) : 'Terminado.',
        ));

        return $result['failed'] !== [] ? Command::FAILURE : Command::SUCCESS;
    }
}

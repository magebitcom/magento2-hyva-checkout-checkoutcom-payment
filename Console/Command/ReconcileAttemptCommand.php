<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Console\Command;

use Magebit\CheckoutComPayment\Model\Attempt\AttemptMaintenance;
use Magebit\CheckoutComPayment\Model\Attempt\AttemptStore;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Operator command: re-check payment attempts that hold their cart, and release one after verification
 *
 * Without options it runs one background batch (what the cron runs). With --attempt-id it reconciles that attempt
 * with Checkout.com; with --release as well, it releases the attempt only when Checkout.com shows none of its
 * payments taken or pending and no order carries one: its order is cancelled or deleted and its cart reactivated.
 */
class ReconcileAttemptCommand extends Command
{
    private const OPTION_ATTEMPT_ID = 'attempt-id';
    private const OPTION_RELEASE = 'release';

    /**
     * @param AttemptMaintenance $maintenance
     * @param AttemptStore $store
     * @param State $appState
     * @param string|null $name
     */
    public function __construct(
        private readonly AttemptMaintenance $maintenance,
        private readonly AttemptStore $store,
        private readonly State $appState,
        ?string $name = null
    ) {
        parent::__construct($name);
    }

    /**
     * @inheritDoc
     */
    protected function configure(): void
    {
        $this->setName('checkoutcom:attempt:reconcile')
            ->setDescription('Re-check Checkout.com payment attempts that hold their cart, or release one after verification')
            ->addOption(self::OPTION_ATTEMPT_ID, null, InputOption::VALUE_REQUIRED, 'Attempt ID (magebit_checkoutcom_payment_attempt.attempt_id)')
            ->addOption(self::OPTION_RELEASE, null, InputOption::VALUE_NONE, 'Release the attempt once Checkout.com and the orders show no payment taken');
    }

    /**
     * @inheritDoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $this->appState->setAreaCode(Area::AREA_CRONTAB);
        } catch (LocalizedException) {
            // The area is already set
        }

        $attemptId = (int)$input->getOption(self::OPTION_ATTEMPT_ID);
        $release = (bool)$input->getOption(self::OPTION_RELEASE);

        if ($attemptId <= 0) {
            if ($release) {
                $output->writeln('<error>--release needs --attempt-id.</error>');

                return Command::FAILURE;
            }

            foreach ($this->maintenance->reconcileDue() as $state => $count) {
                $output->writeln(sprintf('%s: %d', $state, $count));
            }

            return Command::SUCCESS;
        }

        $attempt = $this->store->get($attemptId);

        if ($attempt === null) {
            $output->writeln('<error>No such attempt.</error>');

            return Command::FAILURE;
        }

        if ($release) {
            $result = $this->maintenance->release($attemptId);
            $output->writeln(sprintf(
                '%s State: %s. %s',
                $result['released'] ? '<info>Released.</info>' : '<error>Not released.</error>',
                $result['state'],
                $result['reason']
            ));

            return $result['released'] ? Command::SUCCESS : Command::FAILURE;
        }

        $output->writeln(sprintf('State: %s', $this->maintenance->reconcileOne($attempt)));

        return Command::SUCCESS;
    }
}

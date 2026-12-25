<?php

namespace App\Command;

use App\Service\Bitrix24DesignerService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:bitrix:check-item-get',
    description: 'Проверка метода crm.item.get: возвращает поля элемента смарт-процесса.',
)]
class CheckBitrixItemGetCommand extends Command
{
    public function __construct(
        private readonly Bitrix24DesignerService $bitrix24,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('entity-type-id', InputArgument::REQUIRED, 'entityTypeId (1042 — Дизайнеры, 1044 — Уведомление)')
            ->addArgument('item-id', InputArgument::REQUIRED, 'ID элемента в Битриксе');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $entityTypeId = (int)$input->getArgument('entity-type-id');
        $itemId = (int)$input->getArgument('item-id');

        $io->title("Проверка crm.item.get: entityTypeId={$entityTypeId}, id={$itemId}");

        // 1. Пробуем через item()->get() с select
        $io->section('1. item()->get($entityTypeId, $itemId, [\'stageId\'])');

        try {
            $result = $this->bitrix24->debugItemGet($entityTypeId, $itemId, ['stageId']);
            $io->success('Метод отработал.');
            $io->writeln('Результат:');
            $io->writeln(var_export($result, true));
        } catch (\Throwable $e) {
            $io->error('Ошибка: ' . $e->getMessage());
        }

        // 2. Пробуем через core->call('crm.item.get', ...)
        $io->section('2. core->call(\'crm.item.get\', [...])');

        try {
            $result = $this->bitrix24->debugCoreCall('crm.item.get', [
                'entityTypeId' => $entityTypeId,
                'id'           => $itemId,
                'select'       => ['stageId', 'title'],
            ]);
            $io->success('Метод отработал.');
            $io->writeln('Результат:');
            $io->writeln(var_export($result, true));
        } catch (\Throwable $e) {
            $io->error('Ошибка: ' . $e->getMessage());
        }

        return Command::SUCCESS;
    }
}
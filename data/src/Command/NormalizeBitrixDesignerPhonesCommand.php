<?php

namespace App\Command;

use App\Service\Bitrix24DesignerService;
use App\Service\PhoneParser;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:bitrix:normalize-designer-phones',
    description: 'Нормализация телефонов дизайнеров в Битрикс24 к E.164 + поиск дублей.',
)]
class NormalizeBitrixDesignerPhonesCommand extends Command
{
    public function __construct(
        private readonly Bitrix24DesignerService $bitrix24,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Только показать, что будет изменено');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = (bool)$input->getOption('dry-run');

        $items = $this->bitrix24->listAllDesigners([
            'id',
            'ufCrm8_1785681675', // телефон
            'ufCrm8_1785681584', // ФИО
        ]);

        $io->writeln(sprintf('Всего дизайнеров: %d', count($items)));

        $toUpdate = 0;
        $skipped = 0;
        $errors = 0;

        $byPhone = []; // phone => [ ['id' => ..., 'fullName' => ...], ... ]

        foreach ($items as $item) {
            $id = (int)$item->id;
            $raw = (string)($item->ufCrm8_1785681675 ?? '');
            $fullName = (string)($item->ufCrm8_1785681584 ?? '');

            if ($raw === '') {
                $skipped++;
                continue;
            }

            $normalized = PhoneParser::normalize($raw);

            if (!PhoneParser::isValid($normalized)) {
                $io->warning("Невалидный телефон, пропуск: id=$id / $raw");
                $skipped++;
                continue;
            }

            $byPhone[$normalized][] = [
                'id'       => $id,
                'fullName' => $fullName,
            ];

            if ($normalized === $raw) {
                $skipped++;
                continue;
            }

            $toUpdate++;
            $io->writeln("id=$id ({$fullName}): $raw → $normalized");

            if (!$dryRun) {
                $ok = $this->bitrix24->updateDesignerItem($id, [
                    'ufCrm8_1785681675' => $normalized,
                ]);

                if (!$ok) {
                    $io->error("Ошибка обновления id=$id");
                    $errors++;
                }
            }
        }

        // Дубли
        $duplicates = array_filter($byPhone, static fn(array $rows) => count($rows) > 1);

        $io->success(sprintf(
            'К обновлению: %d, пропущено: %d, ошибок: %d%s',
            $toUpdate,
            $skipped,
            $errors,
            $dryRun ? ' (dry-run)' : ''
        ));

        if ($duplicates !== []) {
            $io->section(sprintf('Найдено телефонов с дублями: %d', count($duplicates)));

            $totalDupItems = 0;
            foreach ($duplicates as $phone => $rows) {
                $totalDupItems += count($rows);
                $io->writeln(sprintf('  %s:', $phone));
                foreach ($rows as $row) {
                    $io->writeln(sprintf('    ID %d — %s', $row['id'], $row['fullName'] ?: '—'));
                }
            }

            $io->warning(sprintf(
                'Всего карточек-дублей: %d (по %d телефонам). Их нужно объединить вручную или через приложение.',
                $totalDupItems,
                count($duplicates)
            ));
        } else {
            $io->success('Дублей по нормализованному телефону не найдено.');
        }

        return Command::SUCCESS;
    }
}
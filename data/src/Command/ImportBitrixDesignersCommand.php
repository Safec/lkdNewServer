<?php

namespace App\Command;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\Bitrix24DesignerService;
use App\Service\PhoneParser;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:import:bitrix:designers',
    description: 'Импорт дизайнеров из БД в Битрикс24 (смарт-процесс «Дизайнеры»).',
)]
class ImportBitrixDesignersCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserRepository $userRepository,
        private readonly DesignerBitrixSyncService $designerBitrixSync,
        private readonly Bitrix24DesignerService $bitrix24,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $users = $this->userRepository->createQueryBuilder('u')
            ->where('u.phone IS NOT NULL')
            ->andWhere('u.phone != :empty')
            ->setParameter('empty', '')
            ->getQuery()
            ->getResult();

        $io->writeln(sprintf('Найдено пользователей с телефоном: %d', count($users)));

        $created = 0;
        $skipped = 0;
        $errors  = 0;

        foreach ($users as $user) {
            /** @var User $user */
            $phone = (string)$user->getPhone();
            $phoneNorm = PhoneParser::normalize($phone);

            if (!PhoneParser::isValid($phoneNorm)) {
                $io->warning("Невалидный телефон, пропуск: {$user->getId()} / $phone");
                $skipped++;
                continue;
            }

            // Проверка дубля в Битрикс24 по телефону
            $existingId = $this->bitrix24->findDesignerByPhone($phoneNorm);
            if ($existingId !== null) {
                $io->writeln("Пропуск (уже есть в Битрикс24, id=$existingId): $phoneNorm");
                $skipped++;
                continue;
            }

            $profile = $user->getProfile();
            $requisites = $user->getRequisites();

            $designerData = [
                'fullName'     => $profile->getFullName() ?? $requisites->getFullName(),
                'phone'        => $phoneNorm,
                'email'        => $user->getEmail(),
                'telegram'     => $profile->getTelegram(),
                'city'         => $profile->getCity(),
                'assignedById' => 16,
                'sourceId'     => 'WEB',
                'opened'       => 'Y',
                'sourceCustom' => 'Импорт из БД lkd.askona.ru',
            ];

            $itemId = $this->bitrix24->createDesignerItem($designerData);

            if ($itemId === null) {
                $io->error("Ошибка создания в Битрикс24: {$user->getId()} / $phoneNorm");
                $errors++;
                continue;
            }

            $io->writeln("Создан: id={$user->getId()} / $phoneNorm → bitrix_id=$itemId");
            $created++;
        }

        $io->success("Создано: $created, пропущено: $skipped, ошибок: $errors");

        return Command::SUCCESS;
    }
}
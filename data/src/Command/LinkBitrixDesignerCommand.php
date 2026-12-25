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
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:bitrix:link-designer',
    description: 'Ищет дизайнера в Битрикс24 по телефону и сохраняет bitrixDesignerId в User.',
)]
class LinkBitrixDesignerCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserRepository $userRepository,
        private readonly Bitrix24DesignerService $bitrix24,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('phone', null, InputOption::VALUE_REQUIRED, 'Телефон дизайнера (в любом формате)')
            ->addOption('user-id', null, InputOption::VALUE_REQUIRED, 'ID пользователя в БД')
            ->addOption('all', null, InputOption::VALUE_NONE, 'Пройти по всем пользователям с телефоном');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $phone = $input->getOption('phone');
        $userId = $input->getOption('user-id');
        $all = (bool)$input->getOption('all');

        if ($phone === null && $userId === null && !$all) {
            $io->error('Укажи --phone=..., --user-id=... или --all.');
            return Command::FAILURE;
        }

        // Собираем пользователей
        if ($all) {
            $users = $this->userRepository->createQueryBuilder('u')
                ->where('u.phone IS NOT NULL')
                ->andWhere('u.phone != :empty')
                ->setParameter('empty', '')
                ->getQuery()
                ->getResult();
        } elseif ($userId !== null) {
            $user = $this->userRepository->find((int)$userId);
            if ($user === null) {
                $io->error("Пользователь с id={$userId} не найден.");
                return Command::FAILURE;
            }
            $users = [$user];
        } else {
            // По телефону — ищем в БД
            $phoneNorm = PhoneParser::normalize((string)$phone);
            if (!PhoneParser::isValid($phoneNorm)) {
                $io->error("Невалидный телефон: {$phone}");
                return Command::FAILURE;
            }

            $user = $this->userRepository->findOneBy(['phone' => $phoneNorm]);
            if ($user === null) {
                $io->error("Пользователь с телефоном {$phoneNorm} не найден в БД.");
                return Command::FAILURE;
            }
            $users = [$user];
        }

        $found = 0;
        $notFound = 0;
        $skipped = 0;

        foreach ($users as $user) {
            /** @var User $user */
            $rawPhone = (string)$user->getPhone();
            $phoneNorm = PhoneParser::normalize($rawPhone);

            if (!PhoneParser::isValid($phoneNorm)) {
                $io->warning("Невалидный телефон, пропуск: user_id={$user->getId()} / {$rawPhone}");
                $skipped++;
                continue;
            }

            $io->writeln("Ищу: user_id={$user->getId()} / {$phoneNorm}");

            $bitrixId = $this->bitrix24->findDesignerByPhone($phoneNorm);

            if ($bitrixId === null) {
                $io->writeln("  Не найден в Битриксе.");
                $notFound++;
                continue;
            }

            $user->setBitrixDesignerId($bitrixId);
            $this->em->flush();

            $io->writeln("  Найден: bitrix_id={$bitrixId} → сохранён в User.");
            $found++;
        }

        $io->success("Найдено: {$found}, не найдено: {$notFound}, пропущено: {$skipped}");

        return Command::SUCCESS;
    }
}
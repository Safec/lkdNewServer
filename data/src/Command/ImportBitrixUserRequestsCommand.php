<?php

namespace App\Command;

use App\Entity\UserRequest;
use App\Repository\UserRequestRepository;
use App\Service\Bitrix24DesignerService;
use App\Service\PhoneParser;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FilesystemOperator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:import:bitrix:user-requests',
    description: 'Импорт заявок (orderNotification) из БД в Битрикс24 («Уведомление»).',
)]
class ImportBitrixUserRequestsCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserRequestRepository $userRequestRepository,
        private readonly Bitrix24DesignerService $bitrix24,
        private readonly FilesystemOperator $privateStorage,
        private readonly string $assignedById,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $requests = $this->userRequestRepository->createQueryBuilder('r')
            ->where('r.bitrixNotificationId IS NULL')
            ->getQuery()
            ->getResult();

        $io->writeln(sprintf('Найдено заявок без выгрузки: %d', count($requests)));

        $created = 0;
        $skipped = 0;
        $errors  = 0;

        foreach ($requests as $request) {
            /** @var UserRequest $request */
            $data = $request->getData();

            if (($data['type'] ?? null) !== 'Уведомление о заказе') {
                $skipped++;
                continue;
            }

            $user = $request->getUser();

            if ($user === null) {
                $io->warning("Заявка без пользователя, пропуск: {$request->getId()}");
                $skipped++;
                continue;
            }

            $phone = (string)$user->getPhone();
            $phoneNorm = PhoneParser::normalize($phone);

            if (!PhoneParser::isValid($phoneNorm)) {
                $io->warning("Невалидный телефон дизайнера, пропуск: {$request->getId()}");
                $skipped++;
                continue;
            }

            // ===== Поиск/создание дизайнера =====
            $designerBitrixId = $user->getBitrixDesignerId();

            if ($designerBitrixId === null) {
                $designerBitrixId = $this->bitrix24->findDesignerByPhone($phoneNorm);

                if ($designerBitrixId !== null) {
                    $user->setBitrixDesignerId($designerBitrixId);
                    $this->em->flush();
                }
            }

            if ($designerBitrixId === null) {
                $profile = $user->getProfile();
                $designerData = [
                    'fullName'     => $profile->getFullName(),
                    'phone'        => $phoneNorm,
                    'email'        => $user->getEmail(),
                    'telegram'     => $profile->getTelegram(),
                    'city'         => $profile->getCity(),
                    'assignedById' => (int)$this->assignedById,
                    'sourceId'     => 'WEB',
                    'opened'       => 'Y',
                    'sourceCustom' => 'Импорт из БД lkd.askona.ru',
                ];

                $designerBitrixId = $this->bitrix24->createDesignerItem($designerData);

                if ($designerBitrixId !== null) {
                    $user->setBitrixDesignerId($designerBitrixId);
                    $this->em->flush();
                }
            }

            $notificationData = [
                'title'           => sprintf(
                    '%s от %s',
                    $data['type'] ?? 'Заявка',
                    $user->getRequisites()->getFullName() ?? $user->getUserIdentifier()
                ),
                'assignedById'    => (int)$this->assignedById,
                'designerPhone'   => $phoneNorm,
                'clientFullName'  => $data['fullName'] ?? null,
                'clientPhone'     => $data['phone'] ?? null,
                'deliveryAddress' => $data['address'] ?? null,
                'project'         => $this->buildProjectDescription($data),
                'opened'          => 'Y',
                'createdAt'       => $request->getCreatedAt()?->format('d.m.Y'),
            ];

            if ($designerBitrixId !== null) {
                $notificationData['parentId1042'] = $designerBitrixId;
            }

            // Файлы: data['attached'] = ['invoice' => [...], 'project_info' => [...]]
            $filePaths = [];
            foreach (($data['attached'] ?? []) as $files) {
                foreach ((array)$files as $fileName) {
                    if ($this->privateStorage->has($fileName)) {
                        $filePaths[] = $fileName;
                    }
                }
            }

            $zipRelativePath = null;
            if ($filePaths !== []) {
                $zipContent = $this->buildZip($filePaths);
                if ($zipContent !== null) {
                    $zipRelativePath = 'tmp/notification_' . uniqid() . '.zip';
                    $this->privateStorage->write($zipRelativePath, $zipContent);
                }
            }

            $itemId = $this->bitrix24->createNotificationItemWithFilesFromStorage(
                $notificationData,
                $zipRelativePath !== null ? [$zipRelativePath] : []
            );

            if ($itemId === null) {
                if ($zipRelativePath !== null && $this->privateStorage->has($zipRelativePath)) {
                    $this->privateStorage->delete($zipRelativePath);
                }
                $io->error("Ошибка создания в Битрикс24: заявка {$request->getId()}");
                $errors++;
                continue;
            }

            $request->setBitrixNotificationId($itemId);
            $this->em->flush();

// ===== Комментарий в таймлайн с отдельными файлами =====
            if ($filePaths !== []) {
                $this->bitrix24->addNotificationTimelineComment(
                    $itemId,
                    $filePaths,                 // ← отдельные файлы, не ZIP
                    'Файлы уведомления'
                );
            }

            if ($zipRelativePath !== null && $this->privateStorage->has($zipRelativePath)) {
                $this->privateStorage->delete($zipRelativePath);
            }

            $io->writeln("Создана: заявка {$request->getId()} → bitrix_id=$itemId");
            $created++;
        }

        $this->em->flush();

        $io->success("Создано: $created, пропущено: $skipped, ошибок: $errors");

        return Command::SUCCESS;
    }

    private function buildProjectDescription(array $data): string
    {
        $lines = [];
        if (!empty($data['type'])) {
            $lines[] = 'Тип: ' . $data['type'];
        }
        if (!empty($data['productList'])) {
            $lines[] = 'Товары: ' . strip_tags($data['productList']);
        }
        if (!empty($data['question'])) {
            $lines[] = 'Вопрос: ' . $data['question'];
        }
        if (!empty($data['link'])) {
            $lines[] = 'Ссылка: ' . $data['link'];
        }
        if (!empty($data['way'])) {
            $lines[] = 'Куда ответить: ' . $data['way'];
        }
        return implode("\n", $lines);
    }

    private function buildZip(array $filePaths): ?string
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'bitrix_notify_') . '.zip';
        $zip = new \ZipArchive();

        if ($zip->open($tmpFile, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            @unlink($tmpFile);
            return null;
        }

        foreach ($filePaths as $path) {
            if ($this->privateStorage->has($path)) {
                $zip->addFromString(basename($path), $this->privateStorage->read($path));
            }
        }

        $zip->close();
        $content = file_get_contents($tmpFile);
        @unlink($tmpFile);

        return $content === false ? null : $content;
    }
}
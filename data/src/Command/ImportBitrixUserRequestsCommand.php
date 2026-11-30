<?php

namespace App\Command;

use App\Entity\UserRequest;
use App\Repository\UserRequestRepository;
use App\Service\Bitrix24DesignerService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:import:bitrix:user-requests',
    description: 'Импорт заявок из БД в Битрикс24 (смарт-процесс «Уведомление»).',
)]
class ImportBitrixUserRequestsCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserRequestRepository $userRequestRepository,
        private readonly Bitrix24DesignerService $bitrix24,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $requests = $this->userRequestRepository->findAll();

        $io->writeln(sprintf('Найдено заявок: %d', count($requests)));

        $created = 0;
        $skipped = 0;
        $errors  = 0;

        foreach ($requests as $request) {
            /** @var UserRequest $request */
            // Если есть bitrix_id и он заполнен — пропускаем
            if (method_exists($request, 'getBitrixId') && $request->getBitrixId() !== null) {
                $skipped++;
                continue;
            }

            $data = $request->getData();
            $user = $request->getUser();

            if ($user === null) {
                $io->warning("Заявка без пользователя, пропуск: {$request->getId()}");
                $skipped++;
                continue;
            }

            // Формируем уведомление
            $notificationData = [
                'title'           => sprintf('%s от %s', $data['type'] ?? 'Заявка', $user->getRequisites()->getFullName() ?? $user->getUserIdentifier()),
                'assignedById'    => 16,
                'designerPhone'   => $user->getPhone(),
                'clientFullName'  => $data['request_name'] ?? $data['fullName'] ?? null,
                'clientPhone'     => $data['phone'] ?? null,
                'deliveryAddress' => $data['address'] ?? null,
                'project'         => $this->buildProjectDescription($data),
                'opened'          => 'Y',
            ];

            // Файлы (если есть)
            $filePaths = [];
            if (!empty($data['project_files'])) {
                foreach ($data['project_files'] as $fileName) {
                    $path = '/var/www/html/uploads/' . $fileName; // или от kernel.project_dir
                    if (is_file($path)) {
                        $filePaths[] = $path;
                    }
                }
            }

            $itemId = $this->bitrix24->createNotificationItemWithFiles($notificationData, $filePaths);

            if ($itemId === null) {
                $io->error("Ошибка создания в Битрикс24: заявка {$request->getId()}");
                $errors++;
                continue;
            }

            // Сохраняем bitrix_id (если есть сеттер)
            if (method_exists($request, 'setBitrixId')) {
                $request->setBitrixId($itemId);
                $this->em->flush();
            }

            $io->writeln("Создана: заявка {$request->getId()} → bitrix_id=$itemId");
            $created++;
        }

        $io->success("Создано: $created, пропущено: $skipped, ошибок: $errors");

        return Command::SUCCESS;
    }

    private function buildProjectDescription(array $data): string
    {
        $lines = [];
        if (!empty($data['type'])) {
            $lines[] = 'Тип: ' . $data['type'];
        }
        if (!empty($data['product_list'])) {
            $lines[] = 'Товары: ' . strip_tags($data['product_list']);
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
}
<?php

declare(strict_types=1);

namespace App\Application\UseCases\WhatsApp;

use App\Application\DTOs\WhatsApp\ResolvedConversationCompanyDTO;
use App\Application\UseCases\ServiceReminders\AnswerServiceLocationReminderUseCase;
use App\Core\Entities\CompanyEntity;
use App\Core\Entities\McpConnectionEntity;
use App\Core\Entities\WhatsAppConversationEntity;
use App\Core\Exceptions\AssistantUnavailableException;
use App\Core\Exceptions\AudioTranscriptionException;
use App\Core\Interfaces\IBatchRepository;
use App\Core\Interfaces\ICaravanTagReaderGateway;
use App\Core\Interfaces\ICompanyRepository;
use App\Core\Interfaces\IMcpConnectionRepository;
use App\Core\Interfaces\IMcpTokenGateway;
use App\Core\Interfaces\ITranscriptionGateway;
use App\Core\Interfaces\IWhatsAppAssistantGateway;
use App\Core\Interfaces\IWhatsAppChannelRuntime;
use App\Core\Interfaces\IWhatsAppConversationRepository;
use App\Core\Interfaces\IWhatsAppGateway;
use App\Core\ValueObjects\CaravanTagRead;
use App\Core\ValueObjects\InboundWhatsAppMessage;
use App\Core\ValueObjects\WhatsAppMessageRecord;
use App\Core\Services\ServiceReminderReply;
use App\Core\Services\WhatsAppConfirmationReply;
use DateTimeImmutable;

/**
 * Runs one WhatsApp turn: resolves the company, mints a short-lived Sanctum token on the company's
 * MCP connection, calls ai-agent, sends the reply and revokes the token (plan v2, Part 03 §3).
 */
final class ProcessWhatsAppMessageUseCase
{
    public const UNSUPPORTED_NOTICE = 'Por ahora entiendo texto, notas de voz y fotos de caravanas.';
    public const IMAGE_UNREADABLE_NOTICE = 'No pude leer el número de la caravana en la foto. Mandá otra más de cerca, con el número completo y a la luz, o escribime el número.';
    public const IMAGE_TOO_LARGE_NOTICE = 'La foto es muy pesada (10 MB máximo). Mandá otra o escribime el número de la caravana.';
    public const IMAGE_UNAVAILABLE_NOTICE = 'Ahora no puedo leer fotos. Escribime el número de la caravana y te traigo sus datos.';
    /** First words of the text an ear tag photo becomes; the assistant prompt keys on them. */
    public const CARAVAN_PHOTO_PREFIX = '[Foto de caravana]';
    private const MAX_IMAGE_BYTES = 10 * 1024 * 1024;
    public const UNAVAILABLE_NOTICE = 'El asistente no está disponible ahora. Lo que necesites cargar se puede hacer desde el sistema.';
    public const NO_COMPANIES_NOTICE = 'Tu usuario no tiene empresas asignadas.';
    public const AUDIO_TOO_LARGE_NOTICE = 'Las notas de voz pueden durar hasta 2 minutos (16 MB máximo).';
    public const AUDIO_EMPTY_NOTICE = 'No pude escuchar qué dijiste en la nota de voz. ¿Podés repetirla o escribir el mensaje?';
    private const MAX_AUDIO_BYTES = 16 * 1024 * 1024;
    private const MAX_WHATSAPP_TEXT_LENGTH = 4096;
    private const MAX_INTERACTIVE_BODY_LENGTH = 1024;
    private const MAX_LIST_ROWS = 10;
    private const MAX_ROW_TITLE_LENGTH = 24;

    public function __construct(
        private readonly IWhatsAppConversationRepository $conversations,
        private readonly ResolveConversationCompanyUseCase $resolveCompany,
        private readonly IMcpConnectionRepository $mcpConnections,
        private readonly IMcpTokenGateway $tokens,
        private readonly IWhatsAppAssistantGateway $assistant,
        private readonly IWhatsAppGateway $whatsapp,
        private readonly IWhatsAppChannelRuntime $runtime,
        private readonly ITranscriptionGateway $transcription,
        private readonly ICaravanTagReaderGateway $caravanTags,
        private readonly ICompanyRepository $companies,
        private readonly IBatchRepository $batches,
        private readonly AnswerServiceLocationReminderUseCase $answerReminder,
    ) {
    }

    public function __invoke(int $messageId, ?DateTimeImmutable $now = null): void
    {
        $now ??= new DateTimeImmutable();

        $message = $this->conversations->findMessage($messageId);
        if ($message === null || $message->status === WhatsAppMessageRecord::STATUS_ANSWERED) {
            return;
        }

        $conversation = $this->conversations->find($message->conversationId);
        if ($conversation === null) {
            return;
        }

        $to = $this->recipientFor($conversation->getWaId());

        if ($message->wamid !== null && $message->wamid !== '') {
            $this->whatsapp->markReadAndTyping($message->wamid);
        }

        if ($message->kind === InboundWhatsAppMessage::KIND_UNSUPPORTED) {
            $outWamid = $this->whatsapp->sendText($to, self::UNSUPPORTED_NOTICE);
            $this->conversations->recordOutbound(
                $conversation->getId(),
                $conversation->getActiveCompanyId(),
                InboundWhatsAppMessage::KIND_TEXT,
                self::UNSUPPORTED_NOTICE,
                $outWamid
            );
            $this->conversations->markMessage(
                $message->id,
                WhatsAppMessageRecord::STATUS_ANSWERED,
                $conversation->getActiveCompanyId()
            );

            return;
        }

        if ($this->answeredServiceReminder($conversation, $message, $to)) {
            return;
        }

        if ($message->kind === InboundWhatsAppMessage::KIND_AUDIO) {
            $message = $this->transcribeInboundAudio($conversation, $message, $to);
            if ($message === null) {
                return;
            }
        }

        if ($message->kind === InboundWhatsAppMessage::KIND_IMAGE) {
            $message = $this->readInboundCaravanTag($conversation, $message, $to);
            if ($message === null) {
                return;
            }
        }

        $resolution = ($this->resolveCompany)($conversation, $message, $now);

        if ($resolution->outcome === ResolvedConversationCompanyDTO::OUTCOME_NO_COMPANIES) {
            $outWamid = $this->whatsapp->sendText($to, self::NO_COMPANIES_NOTICE);
            $this->conversations->recordOutbound(
                $conversation->getId(),
                null,
                InboundWhatsAppMessage::KIND_TEXT,
                self::NO_COMPANIES_NOTICE,
                $outWamid
            );
            $this->conversations->markMessage($message->id, WhatsAppMessageRecord::STATUS_FAILED, null, 'No companies assigned');

            return;
        }

        if ($resolution->outcome === ResolvedConversationCompanyDTO::OUTCOME_ASK_COMPANY) {
            $this->sendCompanySelectionPrompt($conversation, $to, $resolution->candidates, $resolution->ambiguousMention);

            // If the message was an explicit "cambiar empresa" command, it is not held as pending.
            $refreshed = $this->conversations->findMessage($message->id);
            if ($refreshed !== null && $refreshed->status === WhatsAppMessageRecord::STATUS_RECEIVED) {
                $this->conversations->markMessage($message->id, WhatsAppMessageRecord::STATUS_ANSWERED);
            }

            return;
        }

        if ($resolution->outcome === ResolvedConversationCompanyDTO::OUTCOME_SELECTED_IDLE && $resolution->company !== null) {
            $company = $resolution->company;
            $body = "🏢 *{$company->getName()}*\nElegiste *{$company->getName()}*. ¿Qué necesitás?";
            $outWamid = $this->whatsapp->sendText($to, $body);
            $this->conversations->recordOutbound(
                $conversation->getId(),
                (int) $company->getId(),
                InboundWhatsAppMessage::KIND_TEXT,
                $body,
                $outWamid
            );
            $this->conversations->markMessage(
                $message->id,
                WhatsAppMessageRecord::STATUS_ANSWERED,
                (int) $company->getId()
            );

            return;
        }

        $company = $resolution->company;
        $targetMessage = $resolution->messageToProcess;
        if ($company === null || $targetMessage === null) {
            return;
        }

        $companyId = (int) $company->getId();

        // When a list tap unlocked a pending message, mark the list tap itself as answered.
        if ($targetMessage->id !== $message->id) {
            $this->conversations->markMessage($message->id, WhatsAppMessageRecord::STATUS_ANSWERED, $companyId);
        }

        $idleHours = (int) config('whatsapp.conversation.idle_hours', 6);
        $historyLimit = (int) config('whatsapp.conversation.history_messages', 20);
        $history = $this->conversations->history(
            $conversation->getId(),
            $companyId,
            $now->modify("-{$idleHours} hours"),
            $historyLimit,
            $targetMessage->id
        );

        $userContent = trim((string) ($targetMessage->body ?? ''));
        if ($userContent === '') {
            $this->conversations->markMessage($targetMessage->id, WhatsAppMessageRecord::STATUS_ANSWERED, $companyId);

            return;
        }

        $messages = [
            ...$history,
            ['role' => 'user', 'content' => $userContent],
        ];

        // A confirmation's write is consumed by whatever comes next: run as stored on the Confirmar
        // button or a plain yes, dropped on anything else, so it is never rebuilt nor recorded later.
        $pendingAction = $this->conversations->takePendingAction($conversation->getId());
        $confirmedAction = WhatsAppConfirmationReply::confirms($targetMessage->kind, $targetMessage->body) ? $pendingAction : null;

        $turnReply = $this->runTurnWithCompanyToken($conversation, $company, $messages, $now, $confirmedAction);

        $this->deliverAssistantReply(
            $conversation,
            $company,
            $targetMessage,
            $to,
            $turnReply,
            $resolution->announcedSwitch
        );
    }

    /**
     * Marks the message as failed and notifies the operator when ai-agent is unreachable after retries.
     */
    public function failTurn(int $messageId, string $error): void
    {
        $message = $this->conversations->findMessage($messageId);
        if ($message === null || $message->status === WhatsAppMessageRecord::STATUS_FAILED) {
            return;
        }

        $conversation = $this->conversations->find($message->conversationId);
        if ($conversation === null) {
            return;
        }

        $targetId = $conversation->getPendingMessageId() ?? $message->id;
        $companyId = $conversation->getActiveCompanyId();

        $this->conversations->markMessage($targetId, WhatsAppMessageRecord::STATUS_FAILED, $companyId, $error);
        if ($targetId !== $message->id) {
            $this->conversations->markMessage($message->id, WhatsAppMessageRecord::STATUS_FAILED, $companyId, $error);
        }

        $to = $this->recipientFor($conversation->getWaId());
        $outWamid = $this->whatsapp->sendText($to, self::UNAVAILABLE_NOTICE);
        $this->conversations->recordOutbound(
            $conversation->getId(),
            $companyId,
            InboundWhatsAppMessage::KIND_TEXT,
            self::UNAVAILABLE_NOTICE,
            $outWamid
        );
    }

    /**
     * @param list<CompanyEntity> $candidates
     */
    private function sendCompanySelectionPrompt(
        WhatsAppConversationEntity $conversation,
        string $to,
        array $candidates,
        bool $ambiguousMention
    ): void {
        if (count($candidates) > self::MAX_LIST_ROWS) {
            $body = $ambiguousMention
                ? 'Encontré más de una empresa con ese nombre. Escribí el nombre completo de la empresa en la que querés trabajar.'
                : '¿En qué empresa querés trabajar? Escribí el nombre de la empresa.';

            $outWamid = $this->whatsapp->sendText($to, $body);
            $this->conversations->recordOutbound(
                $conversation->getId(),
                null,
                InboundWhatsAppMessage::KIND_TEXT,
                $body,
                $outWamid
            );

            return;
        }

        $rows = [];
        foreach ($candidates as $company) {
            $rows['company:' . (int) $company->getId()] = mb_substr($company->getName(), 0, self::MAX_ROW_TITLE_LENGTH);
        }

        $body = $ambiguousMention
            ? 'Encontré más de una empresa en tu mensaje. ¿En cuál querés trabajar?'
            : '¿En qué empresa querés trabajar? Elegí una de la lista:';

        $outWamid = $this->whatsapp->sendList($to, $body, 'Elegir empresa', $rows);
        $this->conversations->recordOutbound(
            $conversation->getId(),
            null,
            InboundWhatsAppMessage::KIND_LIST,
            $body,
            $outWamid
        );
    }

    /**
     * @param list<array{role: string, content: string}> $messages
     * @return array{text: string, confirmation: ?string, tools_used: list<string>, grounded: bool}
     */
    private function runTurnWithCompanyToken(
        WhatsAppConversationEntity $conversation,
        CompanyEntity $company,
        array $messages,
        DateTimeImmutable $now,
        ?array $confirmedAction = null
    ): array {
        $companyId = (int) $company->getId();
        $connectionDays = (int) config('whatsapp.tokens.connection_days', 180);
        $turnMinutes = (int) config('whatsapp.tokens.turn_minutes', 15);
        $connectionExpiresAt = $now->modify("+{$connectionDays} days");

        $connectionId = $this->ensureCompanyMcpConnection(
            $conversation->getId(),
            $conversation->getUserId(),
            $companyId,
            $connectionExpiresAt
        );

        $issued = $this->tokens->issue(
            $conversation->getUserId(),
            'WhatsApp turn',
            $now->modify("+{$turnMinutes} minutes")
        );

        $previousTokenId = $this->mcpConnections->swapAccessToken(
            $connectionId,
            $issued->personalAccessTokenId,
            $connectionExpiresAt
        );

        if ($previousTokenId !== null) {
            $this->tokens->revoke($previousTokenId);
        }

        try {
            return $this->assistant->turn(
                token: $issued->plainTextToken,
                tenantHost: $this->runtime->currentTenantHost(),
                companyId: $companyId,
                companyName: $company->getName(),
                messages: $messages,
                appBaseUrl: (string) config('whatsapp.app_base_url', 'http://localhost:3000'),
                confirmedAction: $confirmedAction
            );
        } finally {
            $this->mcpConnections->swapAccessToken($connectionId, null, $connectionExpiresAt);
            $this->tokens->revoke($issued->personalAccessTokenId);
        }
    }

    private function ensureCompanyMcpConnection(
        int $conversationId,
        int $userId,
        int $companyId,
        DateTimeImmutable $expiresAt
    ): int {
        $existingId = $this->conversations->findCompanyConnectionId($conversationId, $companyId);
        if ($existingId !== null) {
            $existing = $this->mcpConnections->findById($existingId);
            if ($existing !== null && !$existing->isRevoked()) {
                return $existingId;
            }
        }

        $created = $this->mcpConnections->save(
            McpConnectionEntity::whatsapp($userId, $companyId, $expiresAt)
        );
        $connectionId = (int) $created->getId();

        $this->conversations->linkCompanyConnection($conversationId, $companyId, $connectionId);

        return $connectionId;
    }

    /**
     * @param array{text: string, confirmation: ?string, tools_used: list<string>, grounded: bool} $turnReply
     */
    private function deliverAssistantReply(
        WhatsAppConversationEntity $conversation,
        CompanyEntity $company,
        WhatsAppMessageRecord $targetMessage,
        string $to,
        array $turnReply,
        bool $announcedSwitch
    ): void {
        $companyId = (int) $company->getId();
        $header = $announcedSwitch
            ? "🏢 Cambié a *{$company->getName()}*"
            : "🏢 *{$company->getName()}*";

        $transcriptionLine = ($targetMessage->kind === InboundWhatsAppMessage::KIND_AUDIO && trim((string) ($targetMessage->body ?? '')) !== '')
            ? '🎙️ _Entendí: «' . trim((string) $targetMessage->body) . '»_'
            : null;
        if ($targetMessage->kind === InboundWhatsAppMessage::KIND_IMAGE) {
            $transcriptionLine = $this->caravanPhotoEchoLine((string) ($targetMessage->body ?? ''));
        }

        $confirmation = isset($turnReply['confirmation']) && is_string($turnReply['confirmation'])
            ? trim($turnReply['confirmation'])
            : '';
        $text = $this->withoutEchoedHeader(trim((string) ($turnReply['text'] ?? '')));

        if ($confirmation !== '') {
            $parts = [$header];
            if ($transcriptionLine !== null) {
                $parts[] = $transcriptionLine;
            }
            if ($text !== '' && $text !== $confirmation) {
                $parts[] = $text;
            }
            $parts[] = $confirmation;

            $buttonBody = mb_substr(implode("\n", $parts), 0, self::MAX_INTERACTIVE_BODY_LENGTH);
            $outWamid = $this->whatsapp->sendButtons($to, $buttonBody, [
                'confirm' => 'Confirmar',
                'cancel' => 'Cancelar',
            ]);

            $this->conversations->recordOutbound(
                $conversation->getId(),
                $companyId,
                InboundWhatsAppMessage::KIND_BUTTON,
                $buttonBody,
                $outWamid,
                is_array($turnReply['pending_action'] ?? null) ? $turnReply['pending_action'] : null
            );
        } elseif (is_array($turnReply['choice'] ?? null)) {
            // A question the user answers with one of its options: the tapped button comes back as its title.
            $parts = [$header];
            if ($transcriptionLine !== null) {
                $parts[] = $transcriptionLine;
            }
            if ($text !== '') {
                $parts[] = $text;
            }
            $parts[] = (string) $turnReply['choice']['question'];

            $buttons = [];
            foreach (array_values($turnReply['choice']['options']) as $index => $label) {
                $buttons['choice_' . ($index + 1)] = (string) $label;
            }

            $buttonBody = mb_substr(implode("\n", $parts), 0, self::MAX_INTERACTIVE_BODY_LENGTH);
            $outWamid = $this->whatsapp->sendButtons($to, $buttonBody, $buttons);
            $this->conversations->recordOutbound(
                $conversation->getId(),
                $companyId,
                InboundWhatsAppMessage::KIND_BUTTON,
                $buttonBody,
                $outWamid
            );
        } else {
            $headerBlock = $transcriptionLine !== null ? "{$header}\n{$transcriptionLine}" : $header;
            $fullText = $text !== '' ? "{$headerBlock}\n{$text}" : $headerBlock;
            foreach ($this->splitMessage($fullText) as $chunk) {
                $outWamid = $this->whatsapp->sendText($to, $chunk);
                $this->conversations->recordOutbound(
                    $conversation->getId(),
                    $companyId,
                    InboundWhatsAppMessage::KIND_TEXT,
                    $chunk,
                    $outWamid
                );
            }
        }

        $this->conversations->markMessage(
            $targetMessage->id,
            WhatsAppMessageRecord::STATUS_ANSWERED,
            $companyId,
            null,
            $turnReply['tools_used'] ?? [],
            $turnReply['grounded'] ?? false
        );
    }

    private function transcribeInboundAudio(
        WhatsAppConversationEntity $conversation,
        WhatsAppMessageRecord $message,
        string $to
    ): ?WhatsAppMessageRecord {
        $rawBody = trim((string) ($message->body ?? ''));
        if (!str_starts_with($rawBody, 'media:')) {
            if ($rawBody !== '') {
                return $message;
            }

            $this->replyAndClose($conversation, $message, $to, self::AUDIO_EMPTY_NOTICE);

            return null;
        }

        $mediaId = trim(substr($rawBody, strlen('media:')));
        if ($mediaId === '') {
            $this->replyAndClose($conversation, $message, $to, self::AUDIO_EMPTY_NOTICE);

            return null;
        }

        $media = $this->whatsapp->downloadMedia($mediaId);
        if ($media === null) {
            throw AssistantUnavailableException::failed('No se pudo descargar la nota de voz.');
        }

        $fileSize = $media['file_size'] ?? strlen($media['bytes']);
        if ($fileSize > self::MAX_AUDIO_BYTES || strlen($media['bytes']) > self::MAX_AUDIO_BYTES) {
            $this->replyAndClose($conversation, $message, $to, self::AUDIO_TOO_LARGE_NOTICE);

            return null;
        }

        $vocabulary = $this->buildTranscriptionVocabulary($conversation);

        try {
            $result = $this->transcription->transcribe($media['bytes'], $media['mime_type'], $vocabulary);
        } catch (AudioTranscriptionException $e) {
            $this->replyAndClose($conversation, $message, $to, $e->getMessage());

            return null;
        }

        $maxSeconds = (int) config('whatsapp.audio.max_seconds', 120);
        if ($result['duration_seconds'] !== null && $result['duration_seconds'] > $maxSeconds) {
            $this->replyAndClose($conversation, $message, $to, self::AUDIO_TOO_LARGE_NOTICE);

            return null;
        }

        $transcribedText = trim($result['text']);
        if ($transcribedText === '') {
            $this->replyAndClose($conversation, $message, $to, self::AUDIO_EMPTY_NOTICE);

            return null;
        }

        $this->conversations->updateMessageTranscription(
            $message->id,
            $transcribedText,
            $result['duration_seconds']
        );

        return $this->conversations->findMessage($message->id);
    }

    /**
     * An ear tag photo becomes the text the assistant gets: the number read (plus ambiguous readings)
     * and the caption, if any. Nothing is looked up here: the assistant uses the same tools as a
     * typed number, so only an exact match is taken as the animal.
     */
    private function readInboundCaravanTag(
        WhatsAppConversationEntity $conversation,
        WhatsAppMessageRecord $message,
        string $to
    ): ?WhatsAppMessageRecord {
        $rawBody = trim((string) ($message->body ?? ''));
        if (!str_starts_with($rawBody, 'media:')) {
            // Already read (a retried turn): the body is the text the photo became.
            if ($rawBody !== '') {
                return $message;
            }

            $this->replyAndClose($conversation, $message, $to, self::IMAGE_UNREADABLE_NOTICE);

            return null;
        }

        $lines = explode("\n", $rawBody, 2);
        $mediaId = trim(substr($lines[0], strlen('media:')));
        $caption = trim($lines[1] ?? '');
        if ($mediaId === '') {
            $this->replyAndClose($conversation, $message, $to, self::IMAGE_UNREADABLE_NOTICE);

            return null;
        }

        $media = $this->whatsapp->downloadMedia($mediaId);
        if ($media === null) {
            $this->replyAndClose($conversation, $message, $to, self::IMAGE_UNAVAILABLE_NOTICE);

            return null;
        }

        $fileSize = $media['file_size'] ?? strlen($media['bytes']);
        if ($fileSize > self::MAX_IMAGE_BYTES || strlen($media['bytes']) > self::MAX_IMAGE_BYTES) {
            $this->replyAndClose($conversation, $message, $to, self::IMAGE_TOO_LARGE_NOTICE);

            return null;
        }

        try {
            $read = $this->caravanTags->read($media['bytes'], $media['mime_type']);
        } catch (AssistantUnavailableException) {
            $this->replyAndClose($conversation, $message, $to, self::IMAGE_UNAVAILABLE_NOTICE);

            return null;
        }

        if (!$read->isReadable()) {
            $this->replyAndClose($conversation, $message, $to, self::IMAGE_UNREADABLE_NOTICE);

            return null;
        }

        $this->conversations->updateMessageBody($message->id, $this->caravanPhotoText($read, $caption));

        return $this->conversations->findMessage($message->id);
    }

    /**
     * The company header and the voice/photo echo are the system's: when the model copies them from
     * the history, its copy is dropped so the reply does not show them twice.
     */
    private function withoutEchoedHeader(string $text): string
    {
        $lines = explode("\n", $text);
        while ($lines !== [] && preg_match('/^\s*(🏢|📷 _Leí|🎙️ _Entendí)/u', $lines[0]) === 1) {
            array_shift($lines);
        }

        return trim(implode("\n", $lines));
    }

    private function caravanPhotoText(CaravanTagRead $read, string $caption): string
    {
        $text = self::CARAVAN_PHOTO_PREFIX . " Número leído: {$read->identification}.";
        if ($read->alternatives !== []) {
            $text .= ' Otras lecturas posibles: ' . implode(', ', $read->alternatives) . '.';
        }
        // A photo alone is a chute identification: it asks for the caravan's card.
        $text .= $caption !== ''
            ? "\nTexto de la foto: {$caption}"
            : "\nPedido: la ficha de esta caravana.";

        return $text;
    }

    private function caravanPhotoEchoLine(string $body): ?string
    {
        $prefix = preg_quote(self::CARAVAN_PHOTO_PREFIX, '/');
        if (preg_match("/^{$prefix} Número leído: ([^\n]+?)\.(?: |\n|$)/u", $body, $m) !== 1) {
            return null;
        }

        return "📷 _Leí la caravana {$m[1]}_";
    }

    /**
     * @return list<string>
     */
    private function buildTranscriptionVocabulary(WhatsAppConversationEntity $conversation): array
    {
        $terms = [];
        foreach ($this->companies->getForUser($conversation->getUserId()) as $company) {
            $name = trim($company->getName());
            if ($name !== '') {
                $terms[] = $name;
            }
        }

        $activeCompanyId = $conversation->getActiveCompanyId();
        if ($activeCompanyId !== null) {
            foreach ($this->batches->findActiveNamesByCompanyId($activeCompanyId) as $batchName) {
                $trimmed = trim($batchName);
                if ($trimmed !== '') {
                    $terms[] = $trimmed;
                }
            }
        }

        return array_values(array_unique($terms));
    }

    private function replyAndClose(
        WhatsAppConversationEntity $conversation,
        WhatsAppMessageRecord $message,
        string $to,
        string $notice
    ): void {
        $outWamid = $this->whatsapp->sendText($to, $notice);
        $this->conversations->recordOutbound(
            $conversation->getId(),
            $conversation->getActiveCompanyId(),
            InboundWhatsAppMessage::KIND_TEXT,
            $notice,
            $outWamid
        );
        $this->conversations->markMessage(
            $message->id,
            WhatsAppMessageRecord::STATUS_ANSWERED,
            $conversation->getActiveCompanyId()
        );
    }

    /**
     * @return list<string>
     */
    private function splitMessage(string $text): array
    {
        if (mb_strlen($text) <= self::MAX_WHATSAPP_TEXT_LENGTH) {
            return [$text];
        }

        $chunks = [];
        $remaining = $text;

        while (mb_strlen($remaining) > self::MAX_WHATSAPP_TEXT_LENGTH) {
            $slice = mb_substr($remaining, 0, self::MAX_WHATSAPP_TEXT_LENGTH);
            $lastNewline = mb_strrpos($slice, "\n");
            $cut = ($lastNewline !== false && $lastNewline > 1000) ? $lastNewline : self::MAX_WHATSAPP_TEXT_LENGTH;

            $chunks[] = trim(mb_substr($remaining, 0, $cut));
            $remaining = ltrim(mb_substr($remaining, $cut));
        }

        if ($remaining !== '') {
            $chunks[] = $remaining;
        }

        return $chunks;
    }

    /**
     * «Sí» / «Hubo cambios» of a service location reminder (P27): answered here, in the reminder's
     * company, without the assistant. After «Hubo cambios» the conversation stays in that company, so
     * what the user tells next reaches the assistant with the reminder in its history.
     */
    private function answeredServiceReminder(WhatsAppConversationEntity $conversation, WhatsAppMessageRecord $message, string $to): bool
    {
        $choice = $message->kind === InboundWhatsAppMessage::KIND_BUTTON ? ServiceReminderReply::parse($message->choiceId) : null;
        $answer = $choice !== null ? ($this->answerReminder)($choice['reminder_id'], $choice['answer'], $conversation->getUserId()) : null;
        if ($answer === null) {
            return false;
        }

        $this->conversations->setActiveCompany($conversation->getId(), $answer['company_id']);
        $outWamid = $this->whatsapp->sendText($to, $answer['reply']);
        $this->conversations->recordOutbound($conversation->getId(), $answer['company_id'], InboundWhatsAppMessage::KIND_TEXT, $answer['reply'], $outWamid);
        $this->conversations->markMessage($message->id, WhatsAppMessageRecord::STATUS_ANSWERED, $answer['company_id']);

        return true;
    }

    private function recipientFor(string $waId): string
    {
        $adminWaId = (string) config('whatsapp.admin.wa_id', '');
        $sendTo = (string) config('whatsapp.admin.send_to', '');

        if ($waId === $adminWaId && $sendTo !== '') {
            return $sendTo;
        }

        return $waId;
    }
}

<?php

declare(strict_types=1);

namespace App\Providers;

use App\Core\Interfaces\IAiClientWriteRepository;
use App\Core\Interfaces\IAssistantConversationRepository;
use App\Core\Interfaces\IAssistantGateway;
use App\Core\Interfaces\IFiscalDocumentReader;
use App\Core\Interfaces\IFiscalItemMatcher;
use App\Core\Interfaces\ILiveTranscriptionGateway;
use App\Core\Interfaces\IMcpAuthorizationCodeRepository;
use App\Core\Interfaces\IMcpConnectionRepository;
use App\Core\Interfaces\IMcpOAuthClientRepository;
use App\Core\Interfaces\IMcpTokenGateway;
use App\Core\Interfaces\IOCRProvider;
use App\Core\Interfaces\ITaskRepository;
use App\Core\Interfaces\ICaravanTagReaderGateway;
use App\Core\Interfaces\ITranscriptionGateway;
use App\Core\Interfaces\IWhatsAppAssistantGateway;
use App\Core\Interfaces\IWhatsAppChannelRuntime;
use App\Core\Interfaces\IWhatsAppConversationRepository;
use App\Core\Interfaces\IWhatsAppGateway;
use App\Infrastructure\Assistant\AiAgentAssistantGateway;
use App\Infrastructure\Assistant\AiAgentCaravanTagReaderGateway;
use App\Infrastructure\Assistant\AiAgentLiveTranscriptionGateway;
use App\Infrastructure\Assistant\AiAgentTranscriptionGateway;
use App\Infrastructure\Assistant\AiAgentWhatsAppAssistantGateway;
use App\Infrastructure\Auth\SanctumMcpTokenGateway;
use App\Infrastructure\OCR\AiAgentFiscalDocumentReader;
use App\Infrastructure\OCR\AiAgentFiscalItemMatcher;
use App\Infrastructure\OCR\AiAgentOCRProvider;
use App\Infrastructure\Persistence\DatabaseAiClientWriteRepository;
use App\Infrastructure\Persistence\Eloquent\Repositories\EloquentAssistantConversationRepository;
use App\Infrastructure\Persistence\EloquentMcpAuthorizationCodeRepository;
use App\Infrastructure\Persistence\EloquentMcpConnectionRepository;
use App\Infrastructure\Persistence\EloquentMcpOAuthClientRepository;
use App\Infrastructure\Persistence\EloquentTaskRepository;
use App\Infrastructure\Persistence\EloquentWhatsAppConversationRepository;
use App\Infrastructure\WhatsApp\LaravelWhatsAppChannelRuntime;
use App\Infrastructure\WhatsApp\MetaCloudApiWhatsAppGateway;
use Illuminate\Support\ServiceProvider;

final class AssistantServiceProvider extends ServiceProvider
{
    /**
     * Bindings for AI Assistant Gateways, OCR Readers, and MCP Protocols.
     *
     * @var array<class-string, class-string>
     */
    public array $bindings = [
        IAiClientWriteRepository::class => DatabaseAiClientWriteRepository::class,
        IAssistantConversationRepository::class => EloquentAssistantConversationRepository::class,
        IAssistantGateway::class => AiAgentAssistantGateway::class,
        IFiscalDocumentReader::class => AiAgentFiscalDocumentReader::class,
        IFiscalItemMatcher::class => AiAgentFiscalItemMatcher::class,
        ILiveTranscriptionGateway::class => AiAgentLiveTranscriptionGateway::class,
        IMcpAuthorizationCodeRepository::class => EloquentMcpAuthorizationCodeRepository::class,
        IMcpConnectionRepository::class => EloquentMcpConnectionRepository::class,
        IMcpOAuthClientRepository::class => EloquentMcpOAuthClientRepository::class,
        IMcpTokenGateway::class => SanctumMcpTokenGateway::class,
        IOCRProvider::class => AiAgentOCRProvider::class,
        ITaskRepository::class => EloquentTaskRepository::class,
        ITranscriptionGateway::class => AiAgentTranscriptionGateway::class,
        ICaravanTagReaderGateway::class => AiAgentCaravanTagReaderGateway::class,
        IWhatsAppAssistantGateway::class => AiAgentWhatsAppAssistantGateway::class,
        IWhatsAppChannelRuntime::class => LaravelWhatsAppChannelRuntime::class,
        IWhatsAppConversationRepository::class => EloquentWhatsAppConversationRepository::class,
        IWhatsAppGateway::class => MetaCloudApiWhatsAppGateway::class,
    ];
}

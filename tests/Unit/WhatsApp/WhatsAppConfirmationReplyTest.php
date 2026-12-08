<?php

declare(strict_types=1);

namespace Tests\Unit\WhatsApp;

use App\Core\Services\WhatsAppConfirmationReply;
use PHPUnit\Framework\TestCase;

class WhatsAppConfirmationReplyTest extends TestCase
{
    public function test_the_button_and_a_plain_yes_typed_or_said_confirm(): void
    {
        $this->assertTrue(WhatsAppConfirmationReply::confirms('button', 'Confirmar'));
        foreach (['sí', 'Si', 'SI!', 'dale', 'Ok', 'okey 👍', 'confirmo', 'Confirmar', 'listo', 'sí, confirmo', 'Sí.'] as $yes) {
            $this->assertTrue(WhatsAppConfirmationReply::confirms('text', $yes), $yes);
        }
        $this->assertTrue(WhatsAppConfirmationReply::confirms('audio', 'Sí, dale.'));
    }

    public function test_anything_else_does_not(): void
    {
        $this->assertFalse(WhatsAppConfirmationReply::confirms('button', 'Cancelar'));
        foreach (['no', 'sí, pero la 1007 era hembra', 'esperá', 'si querés', 'cancelar', ''] as $other) {
            $this->assertFalse(WhatsAppConfirmationReply::confirms('text', $other), $other);
        }
    }

    public function test_the_cancel_button_and_a_plain_no_cancel_but_a_change_does_not(): void
    {
        foreach (['Cancelar', 'no', 'No.', 'cancelá', 'no, cancelar'] as $no) {
            $this->assertTrue(WhatsAppConfirmationReply::cancels($no), $no);
        }
        foreach (['no, mandalo a Torada', 'sí', 'esperá', ''] as $other) {
            $this->assertFalse(WhatsAppConfirmationReply::cancels($other), $other);
        }
    }
}

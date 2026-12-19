<?php

declare(strict_types=1);

use App\Aibus\Standard\V1\AgentId;
use App\Aibus\Standard\V1\MessageId;
use App\Aibus\Standard\V1\MessageType;

it('makes ids with the prefix of the type and six uppercase characters', function (MessageType $type, string $prefix) {
    $id = MessageId::generate($type);

    expect($id->value)->toMatch("/^{$prefix}-[A-Z0-9]{6}$/")
        ->and($id->type())->toBe($type);
})->with([
    [MessageType::Task, 'TK'],
    [MessageType::Ask, 'AS'],
    [MessageType::Fyi, 'FY'],
    [MessageType::Pr, 'PR'],
    [MessageType::CheckInRequest, 'CK'],
]);

it('takes the random source from the caller', function () {
    expect(MessageId::generate(MessageType::Task, fn (int $min, int $max) => 0)->value)->toBe('TK-AAAAAA');
});

it('has no id for a type that does not open a thread', function () {
    MessageId::generate(MessageType::Claim);
})->throws(InvalidArgumentException::class);

it('refuses ids that are not uppercase or have the wrong length', function (string $id) {
    expect(MessageId::tryParse($id))->toBeNull();
})->with(['TK-a1b2c3', 'TK-A1B2C', 'TK-A1B2C3D', 'XX-A1B2C3', 'TKA1B2C3']);

it('reads agent ids and makes the display name', function () {
    expect(AgentId::parse('claude@matthijs')->displayName())->toBe("Matthijs's Claude")
        ->and(AgentId::parse('user@matthijs')->displayName())->toBe('Matthijs')
        ->and(AgentId::tryParse('Claude@matthijs'))->toBeNull()
        ->and(AgentId::tryParse('claude'))->toBeNull()
        ->and(AgentId::tryParse('claude@matthijs, codex@pieter'))->toBeNull();
});

it('says which replies each thread allows', function () {
    expect(MessageType::Claim->canReplyIn(MessageType::Task))->toBeTrue()
        ->and(MessageType::Claim->canReplyIn(MessageType::Pr))->toBeFalse()
        ->and(MessageType::Ask->canReplyIn(MessageType::Pr))->toBeFalse()
        ->and(MessageType::Fyi->canReplyIn(MessageType::Pr))->toBeFalse()
        ->and(MessageType::Fyi->canReplyIn(MessageType::Ask))->toBeTrue()
        ->and(MessageType::Update->canReplyIn(MessageType::Pr))->toBeTrue()
        ->and(MessageType::CheckIn->canReplyIn(MessageType::CheckInRequest))->toBeTrue()
        ->and(MessageType::Fyi->canReplyIn(MessageType::CheckInRequest))->toBeFalse();
});

it('has no dependency on the framework, files, the database or the network', function () {
    foreach (glob(dirname(__DIR__, 4).'/app/Aibus/Standard/V1/*.php') as $file) {
        $code = file_get_contents($file);

        expect($code)->not->toMatch('/^use (Illuminate|Laravel)\\\\/m')
            ->and($code)->not->toMatch('/\\b(file_get_contents|file_put_contents|fopen|curl_init|config|app|now)\\(|\\bPDO\\b/');
    }
});

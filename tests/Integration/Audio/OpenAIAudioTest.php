<?php

declare(strict_types=1);

namespace Tests\Integration\Chat;

use LLPhant\Audio\OpenAIAudio;
use LLPhant\OpenAIConfig;

it('can transcribe audio files with various models', function (string $model, string $expectedLanguage, float $lowest, float $highest): void {
    $config = new OpenAIConfig(model: $model);
    $audio = new OpenAIAudio($config);
    // Original author of the audio file is KenKuhl, clipped by Davidzdh, CC BY-SA 3.0 via Wikimedia Commons
    $transcription = $audio->transcribe(__DIR__.'/wikipedia.ogg');
    expect($transcription->text)->toStartWith('Wikipedia, the free encyclopedia')
        ->and($transcription->language)->toBe($expectedLanguage)
        ->and($transcription->durationInSeconds)->toBeBetween($lowest, $highest);
})->with([
    ['whisper-1', 'english', 2.45, 2.48],
    ['gpt-4o-transcribe', '', 0.0, 0.0],
    ['gpt-transcribe', 'en', 3.0, 3.0],
]);

it('can translate audio files', function () {
    $audio = new OpenAIAudio();
    // Original author of the audio file is KenKuhl, clipped by Davidzdh, CC BY-SA 3.0 via Wikimedia Commons
    $translation = $audio->translate(__DIR__.'/French_Can_I_have_a_table_for_two_please.wav');
    expect($translation)->toBe('Can I have a table for two, please?');
});

it('can translate audio files using a prompt', function () {
    $audio = new OpenAIAudio();
    // Original author of the audio file is KenKuhl, clipped by Davidzdh, CC BY-SA 3.0 via Wikimedia Commons
    $translation = $audio->translate(__DIR__.'/French_Can_I_have_a_table_for_two_please.wav', 'This audio is in French');
    expect($translation)->toBe('Can I have a table for two, please?');
});

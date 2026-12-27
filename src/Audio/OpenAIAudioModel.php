<?php

namespace LLPhant\Audio;

enum OpenAIAudioModel: string
{
    case Whisper1 = 'whisper-1';
    case Gpt4o = 'gpt-4o-transcribe';
    case GptTranscribe = 'gpt-transcribe';
}

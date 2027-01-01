<?php

namespace LLPhant\Audio;

enum OpenAIAudioModel: string
{
    /* @deprecated */
    case Whisper1 = 'whisper-1';
    /* @deprecated */
    case Gpt4o = 'gpt-4o-transcribe';
    case GptTranscribe = 'gpt-transcribe';
}

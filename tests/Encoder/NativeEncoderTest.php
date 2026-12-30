<?php

declare(strict_types=1);

namespace Yethee\Tiktoken\Tests\Encoder;

use Override;
use Yethee\Tiktoken\Encoder;
use Yethee\Tiktoken\Encoder\NativeEncoder;
use Yethee\Tiktoken\EncoderProvider;
use Yethee\Tiktoken\Vocab\Vocab;

use function array_fill;
use function dirname;
use function sprintf;
use function str_repeat;

final class NativeEncoderTest extends EncoderTestCase
{
    public function testEncodeLongWord(): void
    {
        $tokens = $this->getEncoder('cl100k_base')->encode(str_repeat('a', 100_000));

        self::assertSame(array_fill(0, 12_500, 70540), $tokens);
    }

    #[Override]
    protected function getEncoder(string $encoding): Encoder
    {
        return new NativeEncoder(
            $encoding,
            Vocab::fromFile(dirname(__DIR__) . '/Fixtures/' . $encoding . '.tiktoken'),
            sprintf('/%s/u', EncoderProvider::ENCODINGS[$encoding]['pat']),
        );
    }
}

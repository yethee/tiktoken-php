<?php

declare(strict_types=1);

namespace Yethee\Tiktoken\Encoder;

use Override;
use SplMinHeap;
use Stringable;
use Yethee\Tiktoken\Encoder;
use Yethee\Tiktoken\Exception\RegexError;
use Yethee\Tiktoken\Util\EncodeUtil;
use Yethee\Tiktoken\Vocab\Vocab;

use function array_map;
use function array_merge;
use function count;
use function implode;
use function intdiv;
use function preg_last_error_msg;
use function preg_match_all;
use function range;
use function sprintf;
use function strlen;
use function substr;

/** @psalm-import-type NonEmptyByteVector from EncodeUtil */
final class NativeEncoder implements Encoder, Stringable
{
    /**
     * @param non-empty-string $encoding
     * @param non-empty-string $pattern
     */
    public function __construct(private string $encoding, private Vocab $vocab, private string $pattern)
    {
    }

    #[Override]
    public function __toString(): string
    {
        return sprintf('NativeEncoder(encoding="%s", vocab=%d)', $this->encoding, count($this->vocab));
    }

    #[Override]
    public function getEncoding(): string
    {
        return $this->encoding;
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function encode(string $text): array
    {
        if ($text === '') {
            return [];
        }

        if (preg_match_all($this->pattern, $text, $matches) === false) {
            throw new RegexError(sprintf('Matching failed with error: %s', preg_last_error_msg()));
        }

        $tokens = [];

        foreach ($matches[0] as $match) {
            if ($match === '') {
                continue;
            }

            $rank = $this->vocab->tryGetRank($match);

            if ($rank !== null) {
                $tokens[] = $rank;

                continue;
            }

            foreach ($this->mergeBytePairs($match) as $rank) {
                $tokens[] = $rank;
            }
        }

        return $tokens;
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function encodeInChunks(string $text, int $maxTokensPerChunk): array
    {
        if ($text === '') {
            return [];
        }

        if (preg_match_all($this->pattern, $text, $matches) === false) {
            throw new RegexError(sprintf('Matching failed with error: %s', preg_last_error_msg()));
        }

        $chunks = [];
        $tokensInCurrentChunk = [];

        foreach ($matches[0] as $match) {
            if ($match === '') {
                continue;
            }

            $rank = $this->vocab->tryGetRank($match);
            $tokens = $rank !== null ? [$rank] : $this->mergeBytePairs($match);

            if (count($tokensInCurrentChunk) + count($tokens) > $maxTokensPerChunk) {
                $chunks[] = $tokensInCurrentChunk;
                $tokensInCurrentChunk = [];
            }

            $tokensInCurrentChunk = array_merge($tokensInCurrentChunk, $tokens);
        }

        if (count($tokensInCurrentChunk) > 0) {
            $chunks[] = $tokensInCurrentChunk;
        }

        return $chunks;
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function decode(array $tokens): string
    {
        if ($tokens === []) {
            return '';
        }

        return implode(array_map($this->vocab->getToken(...), $tokens));
    }

    /**
     * @param non-empty-string $piece
     *
     * @return list<int>
     */
    private function mergeBytePairs(string $piece): array
    {
        $length = strlen($piece);

        // Parts are identified by their offset in the piece, one byte each at first.
        $next = range(1, $length);
        $previous = range(-1, $length - 2);

        // Rank of a part joined with the next one, by offset of the part.
        $ranks = [];

        // Candidates for the next merge, lowest rank first, then from left to right.
        // A candidate is outdated when its rank differs from the one in $ranks.
        /** @var SplMinHeap<int> $candidates */
        $candidates = new SplMinHeap();

        for ($offset = 0; $offset < $length - 1; $offset++) {
            $rank = $this->vocab->tryGetRank(substr($piece, $offset, 2));

            if ($rank === null) {
                continue;
            }

            $ranks[$offset] = $rank;
            $candidates->insert($rank * $length + $offset);
        }

        while (! $candidates->isEmpty()) {
            $candidate = $candidates->extract();
            $offset = $candidate % $length;

            if (($ranks[$offset] ?? null) !== intdiv($candidate, $length)) {
                continue;
            }

            $merged = $next[$offset];
            $end = $next[$merged];
            $next[$offset] = $end;
            unset($ranks[$offset], $ranks[$merged]);

            if ($end < $length) {
                $previous[$end] = $offset;
                $rank = $this->vocab->tryGetRank(substr($piece, $offset, $next[$end] - $offset));

                if ($rank !== null) {
                    $ranks[$offset] = $rank;
                    $candidates->insert($rank * $length + $offset);
                }
            }

            $before = $previous[$offset];

            if ($before < 0) {
                continue;
            }

            unset($ranks[$before]);
            $rank = $this->vocab->tryGetRank(substr($piece, $before, $end - $before));

            if ($rank === null) {
                continue;
            }

            $ranks[$before] = $rank;
            $candidates->insert($rank * $length + $before);
        }

        $res = [];

        for ($offset = 0; $offset < $length; $offset = $next[$offset]) {
            $res[] = $this->vocab->getRank(substr($piece, $offset, $next[$offset] - $offset));
        }

        return $res;
    }
}

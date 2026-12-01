<?php

declare(strict_types=1);

namespace Simtabi\Laranail\Toolkit\Tests\Unit\Modules\Security;

use LogicException;
use ReflectionMethod;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Group;
use Simtabi\Laranail\Toolkit\Tests\TestCase;
use Simtabi\Laranail\Toolkit\Modules\Security\Token;
use Simtabi\Laranail\Package\Tools\Testing\TestCredentials;

class TokenTest extends TestCase
{
    public function test_hex_encoding_produces_only_hex_chars(): void
    {
        $token = Token::unsigned()->encoding('hex')->length(16)->generate();

        $this->assertMatchesRegularExpression('/^[0-9a-f]+$/', $token);
        $this->assertSame(32, strlen($token)); // 16 bytes -> 32 hex chars
    }

    public function test_base64url_encoding_is_url_safe_with_no_padding(): void
    {
        $token = Token::unsigned()->encoding('base64url')->length(24)->generate();

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $token);
        $this->assertStringNotContainsString('=', $token);
        $this->assertStringNotContainsString('+', $token);
        $this->assertStringNotContainsString('/', $token);
    }

    public function test_base32_encoding_uses_the_rfc4648_alphabet(): void
    {
        $token = Token::unsigned()->encoding('base32')->length(20)->generate();

        $this->assertMatchesRegularExpression('/^[A-Z2-7]+$/', $token);
    }

    public function test_alphanum_encoding_is_mixed_case_alphanumeric(): void
    {
        $token = Token::unsigned()->encoding('alphanum')->length(40)->generate();

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]+$/', $token);
        $this->assertSame(40, strlen($token)); // one symbol per byte
    }

    public function test_numeric_encoding_is_digits_only(): void
    {
        $token = Token::unsigned()->encoding('numeric')->length(8)->generate();

        $this->assertMatchesRegularExpression('/^[0-9]+$/', $token);
        $this->assertSame(8, strlen($token));
    }

    public function test_prefix_is_prepended(): void
    {
        $token = Token::unsigned()->prefix('sk_live_')->encoding('hex')->length(16)->generate();

        $this->assertStringStartsWith('sk_live_', $token);
    }

    public function test_signed_round_trip_verifies_true(): void
    {
        $builder = Token::signed(TestCredentials::secret('signing'))->encoding('hex')->length(32);

        $token = $builder->generate();

        $this->assertTrue($builder->verify($token));
    }

    public function test_signed_token_with_prefix_and_type_round_trips(): void
    {
        $builder = Token::signed(TestCredentials::secret('signing'))->prefix('rt_')->type('reset')->encoding('base64url')->length(32);

        $token = $builder->generate();

        $this->assertStringStartsWith('rt_', $token);
        $this->assertTrue($builder->verify($token));
    }

    public function test_tampered_token_verifies_false(): void
    {
        $builder = Token::signed(TestCredentials::secret('signing'))->encoding('hex')->length(32);
        $token = $builder->generate();

        $this->assertFalse($builder->verify($token . 'x'));
        $this->assertFalse($builder->verify(substr($token, 0, -1)));
    }

    public function test_wrong_secret_verifies_false(): void
    {
        $token = Token::signed('right-secret')->type('reset')->encoding('hex')->length(32)->generate();

        $this->assertFalse(Token::signed('wrong-secret')->type('reset')->encoding('hex')->length(32)->verify($token));
    }

    public function test_token_with_no_dot_verifies_false(): void
    {
        $this->assertFalse(Token::signed('s')->verify('not-a-token'));
    }

    public function test_unsigned_verify_throws(): void
    {
        $this->expectException(LogicException::class);

        Token::unsigned()->verify('whatever.mac');
    }

    public function test_empty_signing_secret_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Token::signed('');
    }

    public function test_length_guard_rejects_out_of_range(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Token::unsigned()->length(4);
    }

    public function test_length_guard_rejects_too_large(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Token::unsigned()->length(2048);
    }

    public function test_invalid_encoding_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Token::unsigned()->encoding('rot13');
    }

    public function test_negative_expiry_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Token::signed('s')->expiresIn(-1);
    }

    public function test_to_string_yields_a_token(): void
    {
        $token = (string) Token::unsigned()->encoding('hex')->length(16);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $token);
    }

    public function test_builder_is_immutable(): void
    {
        $base = Token::unsigned()->encoding('hex')->length(16);
        $longer = $base->length(32);

        $this->assertSame(32, strlen($base->generate()));
        $this->assertSame(64, strlen($longer->generate()));
        $this->assertNotSame($base, $longer);
    }

    #[Group('security')]
    public function test_non_expired_signed_token_verifies_true(): void
    {
        $builder = Token::signed(TestCredentials::secret('signing'))->expiresIn(3600)->encoding('hex')->length(16);
        $token = $builder->generate();

        $this->assertTrue($builder->verify($token));
    }

    #[Group('security')]
    public function test_expired_token_verifies_false(): void
    {
        $secret = TestCredentials::secret('signing');
        $builder = Token::signed($secret)->expiresIn(60)->encoding('hex')->length(16);

        // Hand-build a structurally valid but already-expired token using the SAME
        // signing contract: signedBody = prefix . encoded . pastExpiry, MAC over it.
        $body = bin2hex(random_bytes(16));
        $pastExpiry = (string) (time() - 1);
        $signedBody = $body . '.' . $pastExpiry;
        $mac = rtrim(strtr(base64_encode(hash_hmac('sha256', $signedBody, $secret, true)), '+/', '-_'), '=');
        $expired = $signedBody . '.' . $mac;

        // The MAC is valid (so it passes hash_equals) but the expiry is in the past.
        $this->assertFalse($builder->verify($expired));
    }

    #[Group('security')]
    public function test_tampered_type_is_rejected_by_the_signature(): void
    {
        $builder = Token::signed(TestCredentials::secret('signing'))->type('reset')->encoding('hex')->length(16);
        $token = $builder->generate();

        // Swap the type segment to 'verify' while keeping the original MAC.
        $tampered = str_replace('.reset.', '.verify.', $token);

        $this->assertNotSame($token, $tampered);
        $this->assertFalse($builder->verify($tampered));
    }

    #[Group('security')]
    public function test_a_validly_signed_token_of_another_type_is_rejected(): void
    {
        $secret = TestCredentials::secret('signing');

        // A genuinely-signed token minted for the 'verify' purpose.
        $verifyToken = Token::signed($secret)->type('verify')->encoding('hex')->length(16)->generate();

        // A 'reset' verifier must reject it even though the MAC is valid — a token
        // minted for one purpose cannot be replayed as another.
        $this->assertFalse(Token::signed($secret)->type('reset')->encoding('hex')->length(16)->verify($verifyToken));

        // Sanity: the matching-purpose verifier accepts it.
        $this->assertTrue(Token::signed($secret)->type('verify')->encoding('hex')->length(16)->verify($verifyToken));
    }

    #[Group('security')]
    public function test_embedded_expiry_is_enforced_even_when_the_verifier_omits_expires_in(): void
    {
        $secret = TestCredentials::secret('signing');

        // Hand-build an already-expired but validly-signed token.
        $body = bin2hex(random_bytes(16));
        $pastExpiry = (string) (time() - 1);
        $signedBody = $body . '.' . $pastExpiry;
        $mac = rtrim(strtr(base64_encode(hash_hmac('sha256', $signedBody, $secret, true)), '+/', '-_'), '=');
        $expired = $signedBody . '.' . $mac;

        // A verifier that did NOT set expiresIn() must still honour the token's
        // own embedded expiry.
        $this->assertFalse(Token::signed($secret)->verify($expired));
    }

    #[Group('security')]
    public function test_tokens_are_high_entropy_with_no_collisions(): void
    {
        // A large sample drawn from random_bytes() must not collide, evidencing a
        // CSPRNG source rather than a seeded/weak generator.
        $seen = [];
        for ($i = 0; $i < 2000; $i++) {
            $seen[Token::unsigned()->encoding('hex')->length(16)->generate()] = true;
        }

        $this->assertCount(2000, $seen);
    }

    /**
     * The alphabet guard. `alphabetEncode()` computes
     * `$limit = intdiv(256, $size) * $size`, which is 0 for any alphabet longer
     * than 256 symbols; every byte then takes the redraw branch and calls
     * `random_int(0, -1)`, which throws a ValueError. Both production callers
     * pass a short fixed alphabet, so only reflection can reach the seam -- and
     * without the guard this test fails with ValueError instead of the
     * InvalidArgumentException it asserts, which is what makes it a proof.
     */
    public function test_an_alphabet_larger_than_256_symbols_is_rejected(): void
    {
        $encode = new ReflectionMethod(Token::class, 'alphabetEncode');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must hold 1..256 symbols');

        $encode->invoke(Token::unsigned(), random_bytes(4), str_repeat('a', 257));
    }

    public function test_an_empty_alphabet_is_rejected(): void
    {
        $encode = new ReflectionMethod(Token::class, 'alphabetEncode');

        $this->expectException(InvalidArgumentException::class);

        $encode->invoke(Token::unsigned(), random_bytes(4), '');
    }

    public function test_the_guard_admits_the_largest_valid_alphabet(): void
    {
        // Non-vacuity for the two tests above: 256 is inside the range, so the
        // guard is rejecting the out-of-range case and not everything.
        $encode = new ReflectionMethod(Token::class, 'alphabetEncode');

        $alphabet = '';
        for ($byte = 0; $byte < 256; $byte++) {
            $alphabet .= chr($byte);
        }

        $out = $encode->invoke(Token::unsigned(), random_bytes(8), $alphabet);

        $this->assertSame(8, strlen((string) $out));
    }
}

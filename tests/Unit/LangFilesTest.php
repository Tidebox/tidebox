<?php

namespace Tests\Unit;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * The server translations are really loaded by the framework: with the
 * Italian locale the validation messages, the framework files and every
 * sentence of the baseline lang/it.json come back in Italian.
 */
class LangFilesTest extends TestCase
{
    public function test_validation_required_is_italian(): void
    {
        $english = __('validation.required', ['attribute' => 'nome'], 'en');

        app()->setLocale('it');

        $italian = __('validation.required', ['attribute' => 'nome']);

        $this->assertSame('The nome field is required.', $english);
        $this->assertSame('Il campo nome è richiesto.', $italian);
        $this->assertNotSame($english, $italian);
    }

    public function test_the_validator_uses_italian_messages_and_attribute_names(): void
    {
        $rules = ['name' => 'required', 'email' => 'email', 'password' => 'min:8'];
        $data = ['name' => '', 'email' => 'nope', 'password' => 'short'];

        $english = Validator::make($data, $rules)->errors();

        // The English attribute names in lang/en/validation.php equal what the
        // framework derives from the field name, so English is unchanged.
        $this->assertSame('The name field is required.', $english->first('name'));
        $this->assertSame('The email field must be a valid email address.', $english->first('email'));
        $this->assertSame('The password field must be at least 8 characters.', $english->first('password'));

        app()->setLocale('it');

        $italian = Validator::make($data, $rules)->errors();

        $this->assertSame('Il campo nome è richiesto.', $italian->first('name'));
        $this->assertSame('Indirizzo email non è valido.', $italian->first('email'));
        $this->assertSame('Password deve contenere almeno 8 caratteri.', $italian->first('password'));
    }

    public function test_every_baseline_sentence_is_translated(): void
    {
        $baseline = json_decode(file_get_contents(lang_path('it.json')), true, flags: JSON_THROW_ON_ERROR);

        $this->assertNotEmpty($baseline);

        app()->setLocale('it');

        foreach ($baseline as $sentence => $translation) {
            $this->assertSame($translation, __($sentence));
            $this->assertNotSame($sentence, __($sentence), "[{$sentence}] is not translated.");
        }

        app()->setLocale('en');

        foreach (array_keys($baseline) as $sentence) {
            $this->assertSame($sentence, __($sentence), 'English keeps the source sentence.');
        }
    }

    public function test_the_framework_files_are_translated(): void
    {
        $keys = [
            'auth.failed',
            'auth.password',
            'auth.throttle',
            'pagination.next',
            'pagination.previous',
            'passwords.reset',
            'passwords.sent',
            'passwords.throttled',
            'passwords.token',
            'passwords.user',
            'validation.accepted',
            'validation.between.string',
            'validation.confirmed',
            'validation.email',
            'validation.max.file',
            'validation.unique',
            'validation.attributes.name',
        ];

        foreach ($keys as $key) {
            $english = trans($key, [], 'en');
            $italian = trans($key, [], 'it');

            $this->assertNotSame($key, $italian, "[{$key}] is missing in lang/it.");
            $this->assertNotSame($english, $italian, "[{$key}] is not translated.");
        }
    }

    public function test_italian_messages_keep_the_placeholders_of_the_english_ones(): void
    {
        foreach (['auth', 'pagination', 'passwords', 'validation'] as $namespace) {
            $english = Arr::dot(trans($namespace, [], 'en'));
            $italian = Arr::dot(trans($namespace, [], 'it'));

            foreach ($english as $key => $message) {
                $this->assertSame(
                    $this->placeholders($message),
                    $this->placeholders($italian[$key] ?? ''),
                    "[{$namespace}.{$key}] has different :placeholders in Italian."
                );
            }
        }
    }

    /**
     * @return list<string>
     */
    private function placeholders(string $message): array
    {
        preg_match_all('/:([A-Za-z_]+)/', $message, $matches);

        $names = array_values(array_unique(array_map(strtolower(...), $matches[1])));
        sort($names);

        return $names;
    }
}

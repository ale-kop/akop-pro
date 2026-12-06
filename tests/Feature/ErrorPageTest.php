<?php

namespace Tests\Feature;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * What a visitor gets when something is missing.
 *
 * **Every test here pins `app.debug` to false, and that is the whole point.**
 * The suite inherits `APP_DEBUG=true` from `.env` while production runs with it
 * off, so the two differ in exactly the branch that decides what an error page
 * is. A 404 handler that crashed in production passed 788 tests, because no
 * test had ever asked the question the way production asks it.
 *
 * The crash: the render callback ended in `abort(404)`, which throws a fresh
 * NotFoundHttpException from inside `Handler::renderViaCallbacks()`, where
 * nothing catches it. It unwound past the handler into PHP's fatal error
 * handler, and every missing page answered 500. Flare reported it within a day
 * of being wired.
 */
class ErrorPageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
    }

    public function test_a_missing_page_is_a_404_and_not_a_fatal_error(): void
    {
        $this->get('/nao-existe-em-lugar-nenhum')->assertNotFound();
    }

    /**
     * A `findOrFail()` that finds nothing must reach the same place. It arrives
     * as a NotFoundHttpException rather than a ModelNotFoundException —
     * `Handler::prepareException()` converts it before any callback runs, which
     * is why the callback no longer names ModelNotFoundException.
     */
    public function test_a_missing_model_is_a_404(): void
    {
        Route::middleware('web')->get('/_missing-model', fn () => throw new ModelNotFoundException);

        $this->get('/_missing-model')->assertNotFound();
    }

    /**
     * The reason the callback exists at all: an AJAX caller gets a message it
     * can show in a toast, not an HTML error page it would render as garbage.
     *
     * And because it *is* a toast, it is pt-BR like every other one. It shipped
     * in English, and `ajax-post.js` made that invisible to review: its own
     * fallback table is pt-BR, but `errorBody.message ?? messages[status]` means
     * a message from the server always wins — so the translated fallback sat
     * there unused behind an English string.
     */
    public function test_an_ajax_caller_is_told_in_json(): void
    {
        $this->getJson('/nao-existe-em-lugar-nenhum')
            ->assertNotFound()
            ->assertExactJson(['message' => 'Recurso não encontrado.']);
    }

    /**
     * An exception nothing else catches. Laravel answers an AJAX caller with
     * `Server Error` — English, in a toast — and with debug on, with the
     * exception's own message, which is a developer's sentence and not the
     * customer's. Same answer in both, so a test with debug on is not looking
     * at a different screen than production shows.
     */
    #[DataProvider('debugModes')]
    public function test_an_unexpected_failure_is_told_in_portuguese(bool $debug): void
    {
        config(['app.debug' => $debug]);

        Route::middleware('web')->post('/_explodes', fn () => throw new RuntimeException('Undefined index: deal_id'));

        $this->postJson('/_explodes')
            ->assertStatus(500)
            ->assertExactJson(['message' => 'Erro interno no servidor. Tente novamente em instantes.']);
    }

    /**
     * A page left open past its session: the CSRF token no longer matches, and
     * the framework's message for it is `CSRF token mismatch.`.
     */
    public function test_an_expired_page_is_told_in_portuguese(): void
    {
        Route::middleware('web')->post('/_expired', fn () => throw new TokenMismatchException('CSRF token mismatch.'));

        $this->postJson('/_expired')
            ->assertStatus(419)
            ->assertJsonPath('message', 'Esta página expirou. Recarregue e tente de novo.');
    }

    /**
     * The catch-all must stay out of the way of everything that already has an
     * answer — a 404, a refused validation, a response carried by the exception.
     */
    public function test_the_catch_all_leaves_the_specific_answers_alone(): void
    {
        Route::middleware('web')->post('/_invalid', fn () => throw ValidationException::withMessages(['name' => 'Informe o nome.']));
        Route::middleware('web')->post('/_carried', fn () => throw new HttpResponseException(response()->json(['message' => 'Já existe.'], 409)));

        $this->postJson('/_invalid')->assertStatus(422)->assertJsonPath('message', 'Informe o nome.');
        $this->postJson('/_carried')->assertStatus(409)->assertExactJson(['message' => 'Já existe.']);
        $this->postJson('/nao-existe-em-lugar-nenhum')->assertNotFound()->assertExactJson(['message' => 'Recurso não encontrado.']);
    }

    public static function debugModes(): array
    {
        return ['debug off' => [false], 'debug on' => [true]];
    }

    /**
     * Debug on was the configuration that hid the bug, so it is worth one
     * assertion of its own: the answer must not depend on it.
     */
    public function test_the_answer_does_not_depend_on_debug(): void
    {
        config(['app.debug' => true]);

        $this->get('/nao-existe-em-lugar-nenhum')->assertNotFound();
        $this->getJson('/nao-existe-em-lugar-nenhum')->assertNotFound();
    }
}

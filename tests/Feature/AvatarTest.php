<?php

namespace Tests\Feature;

use App\Models\Media;
use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy;
use App\View\Components\Organization\MemberList;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * Salesperson and organization avatars — and, with them, MediaLibrary's security
 * contract: private disk, `organization_id` on every row, and the only way out
 * through the authorized route.
 */
class AvatarTest extends TestCase
{
    use RefreshesTenantDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('media');
        Storage::fake('public');
    }

    private function image(string $name = 'foto.jpg'): UploadedFile
    {
        return UploadedFile::fake()->image($name, 300, 300);
    }

    /**
     * `UploadedFile::fake()->image()` only ever produces a truecolor PNG —
     * the bug `NormalizePngTransparency` guards against needs a palette
     * (indexed, GIF-style) transparent PNG specifically, the kind common
     * PNG-8 exporters produce.
     */
    private function indexedTransparentPng(string $name = 'logo.png'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'akop-indexed-png').'.png';

        $image = imagecreate(40, 40);
        $transparent = imagecolorallocate($image, 255, 0, 255);
        imagecolortransparent($image, $transparent);
        imagefill($image, 0, 0, $transparent);
        $red = imagecolorallocate($image, 220, 20, 20);
        imagefilledellipse($image, 20, 20, 16, 16, $red);
        imagepng($image, $path);

        return new UploadedFile($path, $name, 'image/png', null, true);
    }

    /**
     * The real path an avatar takes in: the profile form, over AJAX, with the
     * fields the request validates. Every test here starts from a stored image,
     * and going through the endpoint is what keeps them honest about it.
     */
    private function uploadAvatar(User $user): void
    {
        $this->actingAs($user)
            ->patchJson(route('profile.update', $user), [
                'name' => $user->name,
                'email' => $user->email,
                'avatar' => $this->image(),
            ])
            ->assertOk();
    }

    public function test_it_stores_a_user_avatar_inside_the_tenant(): void
    {
        $user = User::factory()->create();

        $this->uploadAvatar($user);

        $media = $user->refresh()->getFirstMedia('avatar');

        $this->assertNotNull($media, 'O upload não gerou linha em media.');
        $this->assertSame($user->organization_id, $media->organization_id);
        $this->assertSame('media', $media->disk);
        Storage::disk('media')->assertExists($media->getPathRelativeToRoot());
    }

    /**
     * The point of the disk change: no media lands in storage/app/public, which
     * is served raw through public/storage without passing any auth.
     */
    public function test_it_never_writes_media_to_the_public_disk(): void
    {
        $user = User::factory()->create();

        $this->uploadAvatar($user);

        $this->assertSame('media', config('media-library.disk_name'));
        $this->assertNull(config('filesystems.disks.media.url'), 'O disco de mídia não pode ter URL pública.');
        $this->assertEmpty(Storage::disk('public')->allFiles());
    }

    public function test_the_owner_can_fetch_the_avatar_through_the_media_route(): void
    {
        $user = User::factory()->create();

        $this->uploadAvatar($user);

        $media = $user->refresh()->getFirstMedia('avatar');

        $this->actingAs($user)
            ->get(route('media.show', ['media' => $media, 'conversion' => 'thumb']))
            ->assertOk();

        $this->actingAs($user)
            ->get(route('media.show', ['media' => $media]))
            ->assertOk();
    }

    public function test_another_organization_cannot_fetch_the_file(): void
    {
        $owner = User::factory()->create();

        $this->uploadAvatar($owner);

        $mediaId = $owner->refresh()->getFirstMedia('avatar')->id;

        // Another tenant: RLS does not let the row appear, so binding does not
        // even find the model — the request dies as a 404, before the policy.
        $intruder = User::factory()->create();

        $this->actingAs($intruder)
            ->get(route('media.show', ['media' => $mediaId, 'conversion' => 'thumb']))
            ->assertNotFound();
    }

    public function test_a_guest_cannot_fetch_the_file(): void
    {
        $user = User::factory()->create();

        $this->uploadAvatar($user);

        $media = $user->refresh()->getFirstMedia('avatar');

        auth()->logout();

        $this->get(route('media.show', ['media' => $media->id, 'conversion' => 'thumb']))
            ->assertRedirect(route('login.create'));
    }

    public function test_the_row_is_invisible_from_outside_the_tenant(): void
    {
        $user = User::factory()->create();

        $this->uploadAvatar($user);

        // With no current tenant, `media`'s RLS policy lets nothing through —
        // not even with the global scopes off, which do not get past RLS.
        Tenancy::forget();

        $this->assertSame(0, Media::withoutGlobalScopes()->count());
    }

    public function test_removing_the_avatar_clears_the_collection(): void
    {
        $user = User::factory()->create();

        $this->uploadAvatar($user);

        $this->assertNotNull($user->refresh()->getFirstMedia('avatar'));

        $this->actingAs($user)->patchJson(route('profile.update', $user), [
            'name' => $user->name,
            'email' => $user->email,
            'remove_avatar' => '1',
        ])->assertOk();

        $this->assertNull($user->refresh()->getFirstMedia('avatar'));
    }

    /**
     * SVG is a document with script: served back to the browser on the app's own
     * origin, it becomes XSS. The explicit `mimes` list is the guarantee — not
     * `image`, which has blocked svg in one version and gone back to accepting it
     * in another.
     *
     * The assertion is on status and message rather than
     * `assertJsonValidationErrors`: the `ValidationException` renderer in
     * bootstrap/app.php returns the app's toast shape
     * (`message`/`title`/`type`), with no `errors` key.
     */
    public function test_it_rejects_an_svg_avatar(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->patchJson(route('profile.update', $user), [
                'name' => $user->name,
                'email' => $user->email,
                'avatar' => UploadedFile::fake()->createWithContent(
                    'logo.svg',
                    '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
                ),
            ])
            ->assertStatus(422)
            ->assertJsonPath('type', 'warning');

        $this->assertNull($user->refresh()->getFirstMedia('avatar'));
    }

    /**
     * Regression: an indexed (palette) transparent PNG — the kind common
     * PNG-8 exporters produce — used to come out of the `thumb` conversion
     * with its transparent area turned solid black. Root cause was a bug in
     * `spatie/image`'s GD driver (`GdDriver::modify()` reads the transparent
     * color off the freshly created blank canvas instead of the source
     * image); `NormalizePngTransparency` sidesteps it by flattening the
     * palette to true color before MediaLibrary ever touches the file.
     */
    public function test_an_indexed_transparent_png_avatar_stays_transparent_after_the_thumb_conversion(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->patchJson(route('profile.update', $user), [
                'name' => $user->name,
                'email' => $user->email,
                'avatar' => $this->indexedTransparentPng(),
            ])
            ->assertOk();

        $media = $user->refresh()->getFirstMedia('avatar');
        $thumb = imagecreatefrompng($media->getPath('thumb'));

        // The corner is background, not the red circle drawn in the middle —
        // it must read as transparent, not opaque black.
        $corner = imagecolorsforindex($thumb, imagecolorat($thumb, 1, 1));

        $this->assertSame(127, $corner['alpha'], 'O canto deveria estar transparente, não preto opaco.');
    }

    /**
     * The picker lives in the account-edit modal (`#main-modal`, "Minha
     * conta"), not on the dashboard itself — the screen has to show it and,
     * when there is an image, point at the media route, not a public disk
     * path.
     */
    public function test_the_account_edit_modal_renders_the_avatar_control(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->getJson(route('profile.edit', $user))
            ->assertOk()
            ->assertJsonPath('content', fn (string $html) => str_contains($html, 'data-ak-avatar')
                && str_contains($html, $user->initials()));

        $this->uploadAvatar($user);

        $media = $user->refresh()->getFirstMedia('avatar');

        $this->actingAs($user)
            ->getJson(route('profile.edit', $user))
            ->assertOk()
            ->assertJsonPath('content', fn (string $html) => str_contains(
                $html,
                e($media->showUrl('thumb')),
            ));
    }

    public function test_an_admin_stores_the_organization_avatar(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->patchJson(route('organization.update'), [
                'name' => 'Aklimar',
                'avatar' => $this->image('marca.png'),
            ])
            ->assertOk();

        $organization = Organization::find($admin->organization_id);
        $media = $organization->getFirstMedia('avatar');

        $this->assertNotNull($media);
        $this->assertSame($organization->id, $media->organization_id);
        $this->assertSame(Organization::class, $media->model_type);
    }

    /**
     * A logo may be wider than tall; the header draws it at a fixed height, so
     * the thumb has to keep the proportions rather than crop to a square.
     */
    public function test_a_wide_logo_keeps_its_proportions_in_the_thumb(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->patchJson(route('organization.update'), [
                'name' => 'Aklimar',
                'avatar' => UploadedFile::fake()->image('marca.png', 800, 200),
            ])
            ->assertOk();

        [$width, $height] = getimagesize(
            Organization::find($admin->organization_id)->getFirstMedia('avatar')->getPath('thumb'),
        );

        $this->assertSame(4, (int) round($width / $height));
        $this->assertGreaterThan(120, $width, 'A thumb de 120px ficaria borrada na altura do cabeçalho.');
    }

    /**
     * Changing the org's logo/name is toast-worthy, not alert-modal-worthy —
     * `showSuccessAlert` (ajax-post.js) only opens the interrupting modal
     * when `reload` is set, so the response must carry the dashboard's
     * `org-brand-slot` instead and never `reload`.
     */
    public function test_updating_the_organization_avatar_returns_a_slot_instead_of_a_reload(): void
    {
        $admin = User::factory()->admin()->create();

        $response = $this->actingAs($admin)
            ->patchJson(route('organization.update'), [
                'name' => 'Aklimar',
                'avatar' => $this->image('marca.png'),
            ])
            ->assertOk();

        $response->assertJsonMissingPath('reload');
        $response->assertJsonPath('updatableSlots.0.id', 'org-brand-slot');
        // An organization that now has a logo can go back to its initials, and
        // can still swap the logo for another.
        $this->assertStringContainsString('Usar iniciais', $response->json('updatableSlots.0.content'));
        $this->assertStringContainsString('Trocar logo', $response->json('updatableSlots.0.content'));
    }

    public function test_a_salesperson_cannot_change_the_organization_avatar(): void
    {
        $salesperson = User::factory()->create();

        $this->actingAs($salesperson)
            ->patchJson(route('organization.update'), [
                'name' => 'Aklimar',
                'avatar' => $this->image(),
            ])
            ->assertForbidden();
    }

    /**
     * `avatarUrl()` reads the `media` relation; without the eager load the team
     * list would run one query per person — and strict mode does not catch that
     * on its own.
     */
    public function test_the_member_list_eager_loads_the_avatar(): void
    {
        $admin = User::factory()->admin()->create();
        User::factory()->count(2)->create(['organization_id' => $admin->organization_id]);

        $this->actingAs($admin)->get(route('organization.index'))->assertOk();

        $members = MemberList::query();

        $this->assertCount(3, $members);
        $members->each(fn (User $member) => $this->assertTrue(
            $member->relationLoaded('media'),
            'A relação media não veio carregada com a lista.',
        ));
    }
}

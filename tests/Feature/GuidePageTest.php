<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\UserGuide;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class GuidePageTest extends TestCase
{
    use DatabaseTransactions;

    public function test_any_panel_user_can_open_the_guide(): void
    {
        $role = Role::firstOrCreate(['name' => 'requester', 'guard_name' => 'web']);
        $user = User::factory()->create();
        $user->assignRole($role);

        $this->actingAs($user)
            ->get('/admin/panduan')
            ->assertOk()
            ->assertSee('Panduan GAIS')
            ->assertSee('Cari menu')
            ->assertSee('Masuk &amp; keluar', false)
            ->assertSee('Pengajuan Barang')
            ->assertSee('id="menu-pengajuan-barang"', false)
            ->assertSee('videos/panduan/login.mp4', false)
            ->assertSee('Konfirmasi Penerimaan')
            ->assertSee('Masalah umum');
    }

    public function test_every_guide_menu_has_its_videos_recorded(): void
    {
        $shown = array_column(UserGuide::menus(), 'videos', 'id');

        foreach (UserGuide::catalog() as $menu) {
            $this->assertArrayHasKey($menu['id'], $shown, "Menu panduan {$menu['id']} tidak tampil: videonya belum direkam.");
            $this->assertSame($menu['videos'], array_column($shown[$menu['id']], 'id'), "Video menu {$menu['id']} belum lengkap.");
            foreach ($shown[$menu['id']] as $video) {
                $this->assertNotEmpty($video['chapters'], "Video {$video['id']} tidak punya langkah.");
                $this->assertFileExists(public_path(UserGuide::VIDEO_DIR.'/'.$video['id'].'.jpg'));
            }
        }
    }

    public function test_guide_groups_follow_the_sidebar(): void
    {
        $groups = array_unique(array_column(UserGuide::catalog(), 'group'));

        $this->assertSame([], array_diff($groups, array_keys(UserGuide::GROUPS)));
        $this->assertSame('masuk', UserGuide::catalog()[0]['id']);
    }

    public function test_guests_are_sent_to_login(): void
    {
        $this->get('/admin/panduan')->assertRedirect();
    }
}

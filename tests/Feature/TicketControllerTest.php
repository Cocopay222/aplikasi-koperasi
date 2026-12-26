<?php

namespace Tests\Feature;

use App\Enums\TicketStatus;
use App\Enums\UserRole;
use App\Models\Instansi;
use App\Models\MasterAplikasi;
use App\Models\MasterKategori;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class TicketControllerTest extends TestCase
{
    use RefreshDatabase;

    private function createPelapor(): User
    {
        $instansi = Instansi::create([
            'nama_instansi' => 'KSP Sejahtera Uji',
            'alamat' => 'Jl. Telekomunikasi No. 1',
            'no_telp' => '081234567890',
        ]);

        return User::create([
            'nama' => 'PIC Pelapor Uji',
            'email' => 'pelapor.uji.' . uniqid() . '@koperasi.test',
            'password' => Hash::make('password123'),
            'role' => UserRole::PELAPOR,
            'instansi_id' => $instansi->instansi_id,
            'is_verified' => true,
        ]);
    }

    private function createSupport(): User
    {
        return User::create([
            'nama' => 'Tim Support Uji',
            'email' => 'support.uji.' . uniqid() . '@superflow.test',
            'password' => Hash::make('password123'),
            'role' => UserRole::SUPPORT,
            'is_verified' => true,
        ]);
    }

    private function createAplikasi(): MasterAplikasi
    {
        return MasterAplikasi::create([
            'nama_aplikasi' => 'Super Koperasi',
            'deskripsi' => 'Aplikasi operasional koperasi',
            'is_active' => true,
        ]);
    }

    private function createKategori(): MasterKategori
    {
        return MasterKategori::create([
            'nama_kategori' => 'Kendala Login & Akses',
        ]);
    }

    public function test_pelapor_dapat_membuat_tiket_dengan_data_valid(): void
    {
        $pelapor = $this->createPelapor();
        $aplikasi = $this->createAplikasi();

        $response = $this->actingAs($pelapor)->post(route('pelapor.tickets.store'), [
            'aplikasi_id' => $aplikasi->aplikasi_id,
            'permasalahan' => 'Gagal login pada aplikasi kasir koperasi sejak pagi hari.',
        ]);

        $response->assertStatus(302);
        $response->assertSessionHasNoErrors();

        $ticket = Ticket::where('pelapor_id', $pelapor->user_id)->first();
        $this->assertNotNull($ticket);
        $this->assertStringStartsWith('TKT-', $ticket->ticket_id);
        $this->assertEquals(TicketStatus::OPEN, $ticket->status);
    }

    public function test_pembuatan_tiket_gagal_jika_deskripsi_masalah_terlalu_pendek(): void
    {
        $pelapor = $this->createPelapor();

        $response = $this->actingAs($pelapor)->post(route('pelapor.tickets.store'), [
            'aplikasi_id' => null,
            'permasalahan' => 'abc',
        ]);

        $response->assertStatus(302);
        $response->assertSessionHasErrors(['aplikasi_id', 'permasalahan']);
        $this->assertDatabaseCount('tickets', 0);
    }

    public function test_update_support_berhasil_menutup_tiket_dan_mencatat_faq(): void
    {
        $pelapor = $this->createPelapor();
        $support = $this->createSupport();
        $aplikasi = $this->createAplikasi();
        $kategori = $this->createKategori();

        $ticket = Ticket::create([
            'pelapor_id' => $pelapor->user_id,
            'aplikasi_id' => $aplikasi->aplikasi_id,
            'permasalahan' => 'Sinkronisasi saldo harian terputus saat tutup kas.',
            'status' => TicketStatus::PROSES->value,
            'tanggal_input' => now(),
        ]);

        $response = $this->actingAs($support)->put(route('support.tickets.update', $ticket->ticket_id), [
            'status' => TicketStatus::DONE->value,
            'kategori_id' => $kategori->kategori_id,
            'penyelesaian' => 'Melakukan restart service database dan refresh konfigurasi.',
            'pencegahan' => 'Jadwalkan maintenance otomatis setiap akhir pekan.',
            'is_faq' => true,
        ]);

        $response->assertStatus(302);
        $response->assertSessionHasNoErrors();

        $ticket->refresh();
        $this->assertEquals(TicketStatus::DONE, $ticket->status);
        $this->assertEquals($support->user_id, $ticket->pic_support_id);
        $this->assertNotNull($ticket->tanggal_penyelesaian);

        $this->assertDatabaseHas('ticket_logs', [
            'ticket_id' => $ticket->ticket_id,
            'user_id' => $support->user_id,
        ]);

        $this->assertDatabaseHas('faqs', [
            'kategori_id' => $kategori->kategori_id,
            'pertanyaan' => $ticket->permasalahan,
            'jawaban' => 'Melakukan restart service database dan refresh konfigurasi.',
        ]);
    }

    public function test_update_support_gagal_jika_format_request_tidak_valid(): void
    {
        $pelapor = $this->createPelapor();
        $support = $this->createSupport();
        $aplikasi = $this->createAplikasi();

        $ticket = Ticket::create([
            'pelapor_id' => $pelapor->user_id,
            'aplikasi_id' => $aplikasi->aplikasi_id,
            'permasalahan' => 'Kendala mencetak laporan bulanan simpan pinjam.',
            'status' => TicketStatus::OPEN->value,
            'tanggal_input' => now(),
        ]);

        $response = $this->actingAs($support)->put(route('support.tickets.update', $ticket->ticket_id), [
            'status' => '',
        ]);

        $response->assertStatus(302);
        $response->assertSessionHasErrors('status');
    }

    public function test_submit_rating_ditolak_jika_tiket_belum_berstatus_done(): void
    {
        $pelapor = $this->createPelapor();
        $aplikasi = $this->createAplikasi();

        $ticket = Ticket::create([
            'pelapor_id' => $pelapor->user_id,
            'aplikasi_id' => $aplikasi->aplikasi_id,
            'permasalahan' => 'Menu laporan neraca belum muncul pada halaman pelapor.',
            'status' => TicketStatus::OPEN->value,
            'tanggal_input' => now(),
        ]);

        $response = $this->actingAs($pelapor)->post(route('pelapor.tickets.rating', $ticket->ticket_id), [
            'rating' => 5,
            'rating_ulasan' => 'Sangat cepat',
        ]);

        $response->assertStatus(302);
        $response->assertSessionHas('error');

        $ticket->refresh();
        $this->assertNull($ticket->rating);
    }
}


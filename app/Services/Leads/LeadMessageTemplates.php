<?php

namespace App\Services\Leads;

use App\Models\CompanyAbout;
use App\Models\LeadCategory;
use App\Models\LeadFinderSetting;

/**
 * Follow-up texts for Leads (WhatsApp + email). Each search category can
 * have its own; the finder setting holds the default, and the built-in text
 * below is used until someone writes one. The backoffice fills in the
 * placeholders when sales opens WhatsApp or email from a lead.
 */
class LeadMessageTemplates
{
    public const FIELDS = ['wa_template', 'email_subject', 'email_template'];

    /** Shown in {website_perusahaan}; full https URL so WhatsApp and mail apps make it a link. */
    public const COMPANY_WEBSITE = 'https://jcdigital.co.id';

    /** Placeholder => what it becomes (shown as help in the editor). */
    public const PLACEHOLDERS = [
        '{salam}' => 'Selamat pagi/siang/sore/malam (sesuai jam kirim)',
        '{nama_usaha}' => 'Nama usaha lead',
        '{kategori}' => 'Kategori lead',
        '{lokasi}' => 'Area/lokasi lead',
        '{alamat}' => 'Alamat lead',
        '{website}' => 'Website lead (kosong bila belum ada)',
        '{status_website}' => 'Kondisi website lead, mis. "belum punya website resmi"',
        '{nama_pengirim}' => 'Nama depan akun yang sedang login',
        '{perusahaan}' => 'Nama perusahaan kita',
        '{website_perusahaan}' => 'Website perusahaan kita',
    ];

    public const BUILT_IN = [
        'wa_template' => "{salam}, saya {nama_pengirim} dari {perusahaan}.\n\n"
            ."Saya lihat {nama_usaha} di Google Maps dan sepertinya {status_website}. Kebetulan kami biasa membantu usaha {kategori} membangun website dan sistem online, supaya pelanggan lebih mudah menemukan dan menghubungi.\n\n"
            ."Kalau berkenan, boleh saya kirimkan beberapa contoh hasil kerja kami? Bisa juga dilihat dulu di website kami: {website_perusahaan}\n\n"
            // No emoji: WhatsApp Desktop shows them as "?" when opened from a link.
            .'Terima kasih.',
        'email_subject' => 'Website dan sistem online untuk {nama_usaha}',
        'email_template' => "Halo Bapak/Ibu di {nama_usaha},\n\n"
            ."Saya {nama_pengirim} dari {perusahaan}. Kami tim pengembang yang membuat website, aplikasi, dan sistem untuk kebutuhan bisnis.\n\n"
            ."Saya menemukan {nama_usaha} saat mencari {kategori} di {lokasi} lewat Google Maps, dan sepertinya {status_website}. Sekarang banyak orang mencari dan membandingkan dulu di Google sebelum datang atau menghubungi, jadi website yang rapi dengan info layanan dan kontak yang jelas biasanya cukup membantu mendatangkan pelanggan baru.\n\n"
            ."Kami bisa membantu mulai dari website profil sampai sistem pemesanan atau booking online, disesuaikan dengan kebutuhan {nama_usaha}. Contoh hasil kerja kami bisa dilihat di {website_perusahaan}.\n\n"
            ."Kalau Bapak/Ibu tertarik, saya dengan senang hati menjelaskan lebih lanjut lewat telepon atau bertemu langsung, tanpa biaya. Cukup balas email ini dengan waktu yang paling nyaman.\n\n"
            ."Terima kasih atas waktunya.\n\n"
            ."Salam,\n"
            ."{nama_pengirim}\n"
            ."{perusahaan}\n"
            .'{website_perusahaan}',
    ];

    /** The default set: the finder setting's text where filled, else the built-in. */
    public static function defaults(): array
    {
        $setting = LeadFinderSetting::current();

        return collect(self::FIELDS)->mapWithKeys(fn ($field) => [$field => filled($setting->{$field}) ? $setting->{$field} : self::BUILT_IN[$field]])->all();
    }

    /**
     * Everything the list needs to build a message: the defaults, each
     * category's own fields (by category label, as stored on a lead) and the
     * company name for {perusahaan}.
     */
    public static function forLeads(): array
    {
        $categories = LeadCategory::query()->get(['label', ...self::FIELDS])
            ->filter(fn (LeadCategory $c) => collect(self::FIELDS)->contains(fn ($f) => filled($c->{$f})))
            ->mapWithKeys(fn (LeadCategory $c) => [mb_strtolower(trim($c->label)) => collect(self::FIELDS)->mapWithKeys(fn ($f) => [$f => $c->{$f}])->all()]);

        return [
            'defaults' => self::defaults(),
            'categories' => (object) $categories->all(),
            'company' => self::companyName(),
            'company_website' => self::COMPANY_WEBSITE,
        ];
    }

    /** Legal name ("PT Jendela Cakra Digital") from Tentang Perusahaan. */
    public static function companyName(): string
    {
        $about = rescue(fn () => CompanyAbout::query()->first(), null, false);

        return $about?->legal_name ?: ($about?->name ?: 'PT Jendela Cakra Digital');
    }

    /** Validation for one template set (category or default). */
    public static function rules(): array
    {
        return [
            'wa_template' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'email_subject' => ['sometimes', 'nullable', 'string', 'max:255'],
            'email_template' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ];
    }
}

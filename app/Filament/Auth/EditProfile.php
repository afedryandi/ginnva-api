<?php

namespace App\Filament\Auth;

use Filament\Facades\Filament;
use Filament\Forms\Components\Component;
use Filament\Forms\Components\Grid;
use Filament\Forms\Components\Group;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Pages\Auth\EditProfile as BaseEditProfile;
use Filament\Support\Enums\MaxWidth;
use Illuminate\Support\HtmlString;

/**
 * Profil sendiri: email boleh dikosongkan oleh karyawan yang masuk dengan No. HP. Email tetap wajib bila akun belum punya No. HP,
 * supaya akun selalu punya satu cara masuk.
 */
class EditProfile extends BaseEditProfile
{
    /**
     * Tata letak 2:1: kolom lebar berisi data akun dan kata sandi (label di atas isian), kolom samping berisi ringkasan akun
     * (peran, toko, kontak) yang hanya dibaca. Isian dan aturan validasinya tetap dari komponen di bawah.
     */
    /** Layout panel biasa (bukan kartu sempit ala halaman login) supaya dua kolom muat. */
    public static function isSimple(): bool
    {
        return false;
    }

    public function getMaxContentWidth(): MaxWidth|string|null
    {
        return MaxWidth::FiveExtraLarge;
    }

    public function form(Form $form): Form
    {
        return $form
            ->inlineLabel(false)
            ->schema([
                Grid::make(['default' => 1, 'lg' => 3])->columnSpanFull()->schema([
                    Group::make()->columnSpan(['lg' => 2])->schema([
                        Section::make('Data akun')
                            ->description('Nama tampil di riwayat aktivitas, email dan No. HP dipakai untuk masuk.')
                            ->columns(['default' => 1, 'md' => 2])
                            ->schema([
                                $this->getNameFormComponent(),
                                $this->getEmailFormComponent(),
                            ]),
                        Section::make('Kata sandi')
                            ->description('Kosongkan kalau tidak ingin mengganti.')
                            ->columns(['default' => 1, 'md' => 2])
                            ->schema([
                                $this->getPasswordFormComponent(),
                                $this->getPasswordConfirmationFormComponent(),
                            ]),
                    ]),
                    Group::make()->columnSpan(['lg' => 1])->schema([
                        Section::make('Akun')->schema([
                            Placeholder::make('account_summary')
                                ->hiddenLabel()
                                ->content(fn (): HtmlString => $this->accountSummary()),
                        ]),
                    ]),
                ]),
            ]);
    }

    /** Ringkasan akun: inisial, peran utama, toko, dan kontak. Gaya inline karena panel memakai CSS Filament terkompilasi. */
    private function accountSummary(): HtmlString
    {
        $user = $this->getUser();
        $initial = e(mb_strtoupper(mb_substr((string) $user->name, 0, 2)));
        $role = $user->primaryRoleName();
        $roleLabel = $role ? e(ucwords(str_replace('_', ' ', $role))) : 'Tanpa peran';
        $rows = array_filter([
            'Toko' => $user->store?->name,
            'No. HP' => $user->phone,
            'Email' => $user->email,
        ], fn ($v) => filled($v));

        $html = '<div style="display:flex;align-items:center;gap:.875rem;margin-bottom:1.25rem">'
            . '<div style="display:flex;align-items:center;justify-content:center;flex-shrink:0;width:3rem;height:3rem;border-radius:9999px;background:rgb(var(--gray-950));color:#fff;font-weight:600;font-size:.9375rem">' . $initial . '</div>'
            . '<div style="min-width:0"><div style="font-weight:600;overflow-wrap:anywhere">' . e($user->name) . '</div>'
            . '<div style="font-size:.8125rem;color:rgb(var(--gray-500))">' . $roleLabel . '</div></div></div>'
            . '<dl style="display:grid;gap:.875rem;margin:0">';

        foreach ($rows as $label => $value) {
            $html .= '<div><dt style="font-size:.75rem;color:rgb(var(--gray-500))">' . e($label) . '</dt>'
                . '<dd style="margin:.125rem 0 0;font-size:.875rem;overflow-wrap:anywhere">' . e($value) . '</dd></div>';
        }

        return new HtmlString($html . '</dl>');
    }

    protected function getEmailFormComponent(): Component
    {
        return TextInput::make('email')
            ->label('Email')
            ->email()
            ->required(fn () => blank(Filament::auth()->user()?->phone))
            ->maxLength(255)
            ->unique(ignoreRecord: true);
    }
}

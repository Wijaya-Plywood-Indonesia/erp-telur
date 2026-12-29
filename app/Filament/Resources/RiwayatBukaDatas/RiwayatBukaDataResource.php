<?php

namespace App\Filament\Resources\RiwayatBukaDatas;

use App\Filament\Resources\RiwayatBukaDatas\Pages\ListRiwayatBukaDatas;
use App\Models\RiwayatBukaData;
use Filament\Forms\Components\DatePicker;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/** Halaman baca-saja: siapa membuka kembali data terkunci, kapan, dan data yang mana. */
class RiwayatBukaDataResource extends Resource
{
    protected static ?string $model = RiwayatBukaData::class;

    protected static string|UnitEnum|null $navigationGroup = 'Master Data';
    protected static ?string $navigationLabel = 'Riwayat Buka Data';
    protected static ?string $modelLabel = 'Riwayat Buka Data';
    protected static ?string $pluralModelLabel = 'Riwayat Buka Data';
    protected static ?string $slug = 'riwayat-buka-data';
    protected static ?int $navigationSort = 11;

    // Ditutup di sini, bukan hanya di policy, karena super_admin melewati policy.
    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('created_at')
                    ->label('Waktu')
                    ->dateTime('d/m/Y H:i')
                    ->sortable(),

                TextColumn::make('nama_pengguna')
                    ->label('Dibuka Oleh')
                    ->searchable(),

                TextColumn::make('aksi')
                    ->label('Aksi')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => RiwayatBukaData::LABEL_AKSI[$state] ?? $state)
                    ->color(fn (string $state) => $state === RiwayatBukaData::AKSI_BUKA ? 'warning' : 'danger'),

                TextColumn::make('jenis_data')
                    ->label('Data')
                    ->formatStateUsing(fn (string $state) => RiwayatBukaData::LABEL_JENIS[$state] ?? $state)
                    ->description(fn (RiwayatBukaData $record) => $record->bagian),

                TextColumn::make('nomor_data')
                    ->label('No. Nota')
                    ->placeholder('-')
                    ->searchable(),

                TextColumn::make('tanggal_data')
                    ->label('Tanggal Data')
                    ->date('d/m/Y')
                    ->sortable(),

                TextColumn::make('validator_sebelumnya')
                    ->label('Validator Sebelumnya')
                    ->placeholder('-'),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                SelectFilter::make('jenis_data')
                    ->label('Data')
                    ->options(RiwayatBukaData::LABEL_JENIS),

                SelectFilter::make('aksi')
                    ->label('Aksi')
                    ->options(RiwayatBukaData::LABEL_AKSI),

                Filter::make('waktu')
                    ->schema([
                        DatePicker::make('dari')->label('Dibuka dari'),
                        DatePicker::make('sampai')->label('Dibuka sampai'),
                    ])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['dari'] ?? null, fn (Builder $q, $tgl) => $q->whereDate('created_at', '>=', $tgl))
                        ->when($data['sampai'] ?? null, fn (Builder $q, $tgl) => $q->whereDate('created_at', '<=', $tgl))),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRiwayatBukaDatas::route('/'),
        ];
    }
}

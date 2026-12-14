<?php

namespace App\Filament\Resources\VentaFiscalPos;

use App\Application\Fiscal\FiscalOutboxService;
use App\Application\Fiscal\InvalidacionCcfService;
use App\Application\Printing\QueueTicketResult;
use App\Application\Printing\ReprintDte;
use App\Enums\EstadoVentaFiscal;
use App\Enums\TipoDocumento;
use App\Filament\Resources\VentaFiscalPos\Pages\ManageVentasFiscales;
use App\Models\ContribuyenteFrecuente;
use App\Models\VentaFiscalPos;
use App\Services\FiscalDocumentoService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Validation\ValidationException;
use UnitEnum;

class VentaFiscalPosResource extends Resource
{
    protected static ?string $model = VentaFiscalPos::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static ?string $navigationLabel = 'Ventas fiscales';

    protected static string|UnitEnum|null $navigationGroup = 'Fiscal';

    protected static ?string $modelLabel = 'venta fiscal';

    protected static ?string $pluralModelLabel = 'ventas fiscales';

    public static function canAccess(): bool
    {
        return auth()->user()?->can('ver_ventas_fiscales') ?? false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('referencia')->label('Referencia')->searchable()->sortable(),
                TextColumn::make('establecimiento.nombre')->label('Establecimiento')->searchable()->sortable(),
                TextColumn::make('estado')->label('Estado')->badge()
                    ->color(fn (?EstadoVentaFiscal $state): string => match ($state) {
                        EstadoVentaFiscal::SINCRONIZADO => 'success',
                        EstadoVentaFiscal::ENVIO_FALLIDO => 'danger',
                        default => 'warning',
                    })
                    ->formatStateUsing(fn (?EstadoVentaFiscal $state): string => $state?->label() ?? 'Sin estado'),
                TextColumn::make('monto_total')->label('Monto')->money('USD')->sortable(),
                TextColumn::make('metodo_pago')->label('Método')->badge(),
                TextColumn::make('fiscal_sale_id')->label('ID fiscal')->placeholder('Sin asignar'),
                TextColumn::make('sincronizado_at')->label('Sincronizado')->dateTime('d/m/Y H:i')->sortable()->placeholder('—'),
                TextColumn::make('created_at')->label('Registrada')->dateTime('d/m/Y H:i')->sortable(),
            ])
            ->filters([
                SelectFilter::make('estado')
                    ->options(collect(EstadoVentaFiscal::cases())
                        ->mapWithKeys(fn (EstadoVentaFiscal $estado): array => [$estado->value => $estado->label()])
                        ->all()),
                SelectFilter::make('establecimiento_id')
                    ->label('Establecimiento')
                    ->relationship('establecimiento', 'nombre'),
            ])
            ->recordActions([
                Action::make('reintentar')
                    ->label('Reintentar envío')
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->color('warning')
                    ->requiresConfirmation()
                    ->visible(fn (VentaFiscalPos $record): bool => in_array($record->estado, [EstadoVentaFiscal::NO, EstadoVentaFiscal::ENVIO_FALLIDO], true) && $record->cola !== null)
                    ->authorize(fn (): bool => auth()->user()?->can('reintentar_sincronizacion_fiscal') ?? false)
                    ->action(function (Action $action): void {
                        $venta = $action->getRecord();

                        if (! $venta instanceof VentaFiscalPos || $venta->cola === null) {
                            return;
                        }

                        app(FiscalOutboxService::class)->reintentar($venta->cola);

                        Notification::make()
                            ->title('Envío reencolado')
                            ->body('La venta volverá a intentar sincronizarse.')
                            ->success()
                            ->send();
                    }),
                Action::make('reimprimir_dte')
                    ->label('Reimprimir DTE')
                    ->icon(Heroicon::OutlinedPrinter)
                    ->color('gray')
                    ->requiresConfirmation()
                    ->visible(fn (VentaFiscalPos $record): bool => $record->estado === EstadoVentaFiscal::SINCRONIZADO && filled($record->codigo_generacion) && filled($record->sello_recepcion))
                    ->authorize(fn (): bool => auth()->user()?->can('ver_ventas_fiscales') ?? false)
                    ->action(function (Action $action): void {
                        $venta = $action->getRecord();

                        if (! $venta instanceof VentaFiscalPos) {
                            return;
                        }

                        $result = app(ReprintDte::class)->handle($venta, auth()->user());

                        if ($result->status === QueueTicketResult::NO_PRINTER) {
                            Notification::make()
                                ->title('Sin impresora de ticket')
                                ->body('No hay una impresora de ticket activa configurada para este establecimiento.')
                                ->warning()
                                ->send();

                            return;
                        }

                        Notification::make()
                            ->title('DTE encolado para impresión')
                            ->body('Se envió la Representación Gráfica del DTE sellado a la impresora de caja.')
                            ->success()
                            ->send();
                    }),
                Action::make('invalidar_y_reemitir_ccf')
                    ->label('Invalidar 01 → CCF')
                    ->icon(Heroicon::OutlinedArrowPathRoundedSquare)
                    ->color('danger')
                    ->modalHeading('Invalidar Factura (01) y emitir Crédito Fiscal (03)')
                    ->modalDescription('Rescinde el DTE-01 en Hacienda (tipoAnulacion = 2), emite el CCF (03) y reasigna el QR del comprobante.')
                    ->visible(fn (VentaFiscalPos $record): bool => $record->estado === EstadoVentaFiscal::SINCRONIZADO
                        && filled($record->codigo_generacion)
                        && filled($record->sello_recepcion)
                        && (string) data_get($record->cola?->payload_envio, 'tipoDte', '01') === '01')
                    ->authorize(fn (): bool => auth()->user()?->can('solicitar_documento_fiscal') ?? false)
                    ->schema([
                        TextInput::make('motivo')
                            ->label('Motivo de invalidación')
                            ->default('Cliente solicita Crédito Fiscal (CCF)')
                            ->required()
                            ->minLength(5)
                            ->maxLength(250),
                        Grid::make(3)->schema([
                            TextInput::make('nombre_responsable')->label('Responsable (quien anula)')->required()->maxLength(100),
                            Select::make('tip_doc_responsable')->label('Tipo doc.')->options(['13' => 'DUI', '36' => 'NIT'])->default('13')->required(),
                            TextInput::make('num_doc_responsable')->label('Documento responsable')->required()->maxLength(25),
                        ]),
                        Grid::make(3)->schema([
                            TextInput::make('nombre_solicita')->label('Solicitante (cliente)')->required()->maxLength(100),
                            Select::make('tip_doc_solicita')->label('Tipo doc.')->options(['13' => 'DUI', '36' => 'NIT'])->default('13')->required(),
                            TextInput::make('num_doc_solicita')->label('Documento solicitante')->required()->maxLength(25),
                        ]),
                        Select::make('contribuyente_frecuente_id')
                            ->label('Cargar contribuyente frecuente (opcional)')
                            ->options(fn (VentaFiscalPos $record): array => ContribuyenteFrecuente::query()
                                ->where('establecimiento_id', $record->establecimiento_id)
                                ->orderBy('nombre')
                                ->get()
                                ->mapWithKeys(fn (ContribuyenteFrecuente $c): array => [$c->getKey() => "{$c->nombre} (NIT {$c->nit} · NRC {$c->nrc})"])
                                ->all())
                            ->searchable()
                            ->live()
                            ->afterStateUpdated(function (?int $state, Set $set): void {
                                if (! $state) {
                                    return;
                                }
                                $c = ContribuyenteFrecuente::find($state);
                                if (! $c) {
                                    return;
                                }
                                $set('nit', $c->nit);
                                $set('nrc', $c->nrc);
                                $set('nombre', $c->nombre);
                                $set('nombre_comercial', $c->nombre_comercial);
                                $set('cod_actividad', $c->cod_actividad);
                                $set('desc_actividad', $c->desc_actividad);
                                $set('departamento', $c->departamento);
                                $set('municipio', $c->municipio);
                                $set('distrito', $c->distrito);
                                $set('direccion', $c->complemento);
                                $set('telefono', $c->telefono);
                                $set('correo', $c->correo);
                            }),
                        Grid::make(2)->schema([
                            TextInput::make('nit')->label('NIT CCF')->required()->maxLength(18),
                            TextInput::make('nrc')->label('NRC CCF')->required()->maxLength(10),
                            TextInput::make('nombre')->label('Razón social CCF')->required()->maxLength(200),
                            TextInput::make('nombre_comercial')->label('Nombre comercial')->maxLength(150),
                            TextInput::make('cod_actividad')->label('Cód. actividad (5–6 díg.)')->required()->maxLength(6),
                            TextInput::make('desc_actividad')->label('Descripción actividad')->required()->maxLength(150),
                        ]),
                        Grid::make(3)->schema([
                            TextInput::make('departamento')->label('Depto. (2 díg.)')->required()->maxLength(2),
                            TextInput::make('municipio')->label('Muni. (2 díg.)')->required()->maxLength(2),
                            TextInput::make('distrito')->label('Distrito (2 díg.)')->required()->maxLength(2),
                        ]),
                        Grid::make(2)->schema([
                            TextInput::make('direccion')->label('Dirección fiscal')->required()->maxLength(200),
                            TextInput::make('telefono')->label('Teléfono')->maxLength(30),
                            TextInput::make('correo')->label('Correo (6–100, opcional)')->email()->maxLength(100),
                        ]),
                        Checkbox::make('guardar_frecuente')
                            ->label('Guardar contribuyente en frecuentes')
                            ->default(true),
                    ])
                    ->action(function (Action $action, array $data): void {
                        $venta = $action->getRecord();
                        if (! $venta instanceof VentaFiscalPos) {
                            return;
                        }

                        try {
                            $actualizada = app(InvalidacionCcfService::class)->invalidarYReemitirCcf(
                                $venta,
                                $data,
                                $data,
                                auth()->user(),
                                (bool) ($data['guardar_frecuente'] ?? false),
                            );

                            Notification::make()
                                ->title('Factura invalidada y CCF emitido')
                                ->body("Nuevo código de generación: {$actualizada->codigo_generacion}. El QR del comprobante ya apunta al CCF.")
                                ->success()
                                ->send();
                        } catch (ValidationException $e) {
                            Notification::make()
                                ->title('No se pudo completar la invalidación')
                                ->body((string) (collect($e->errors())->flatten()->first() ?? 'Revisa los datos ingresados.'))
                                ->danger()
                                ->send();
                        } catch (\Throwable $e) {
                            Notification::make()
                                ->title('Error de comunicación fiscal')
                                ->body($e->getMessage())
                                ->danger()
                                ->send();
                        }
                    }),
                Action::make('solicitar_documento')
                    ->label('Solicitar documento')
                    ->icon(Heroicon::OutlinedDocumentPlus)
                    ->color('primary')
                    ->visible(fn (VentaFiscalPos $record): bool => $record->estado === EstadoVentaFiscal::SINCRONIZADO)
                    ->authorize(fn (): bool => auth()->user()?->can('solicitar_documento_fiscal') ?? false)
                    ->schema([
                        Select::make('tipo_documento')
                            ->label('Tipo de documento')
                            ->options(collect(TipoDocumento::cases())
                                ->mapWithKeys(fn (TipoDocumento $tipo): array => [$tipo->value => $tipo->label()])
                                ->all())
                            ->native(false)
                            ->required(),
                        Grid::make(2)
                            ->schema([
                                TextInput::make('receptor_nombre')->label('Nombre del receptor')->required()->maxLength(100),
                                TextInput::make('receptor_documento')->label('NIT / DUI')->required()->maxLength(20),
                                Select::make('receptor_tipo_documento')
                                    ->label('Tipo de documento del receptor')
                                    ->options(['NIT' => 'NIT', 'DUI' => 'DUI', 'OTRO' => 'Otro'])
                                    ->native(false)
                                    ->required(),
                            ]),
                    ])
                    ->action(function (Action $action, array $data): void {
                        $venta = $action->getRecord();

                        if (! $venta instanceof VentaFiscalPos) {
                            return;
                        }

                        app(FiscalDocumentoService::class)->solicitar(
                            $venta,
                            TipoDocumento::from($data['tipo_documento']),
                            [
                                'nombre' => $data['receptor_nombre'],
                                'documento' => $data['receptor_documento'],
                                'tipo_documento' => $data['receptor_tipo_documento'],
                            ],
                            auth()->user(),
                        );

                        Notification::make()
                            ->title('Documento solicitado')
                            ->body('La solicitud vence en 48 horas.')
                            ->success()
                            ->send();
                    }),
            ])
            ->toolbarActions([]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageVentasFiscales::route('/'),
        ];
    }
}

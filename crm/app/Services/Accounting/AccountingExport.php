<?php

namespace App\Services\Accounting;

use App\Models\CheckIn;
use App\Models\Registration;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;

/**
 * The Contabilidad list as an Excel book for the accountant: one row per purchase, and one row per concept to
 * invoice in a second sheet.
 */
class AccountingExport
{
    public function write(Builder $query, AccountingBook $book): string
    {
        $path = tempnam(sys_get_temp_dir(), 'contabilidad').'.xlsx';
        $bold = (new Style)->setFontBold();

        $writer = new Writer;
        $writer->openToFile($path);
        $writer->getCurrentSheet()->setName('Compras');
        $writer->addRow(Row::fromValues([
            'Fecha de pago', 'Pedido', 'Estado', 'Edición', 'Facturar a', 'Empresa', 'Tipo de documento', 'Documento o NIT', 'Correo', 'Teléfono',
            'Dirección', 'Código postal', 'Ciudad', 'Departamento', 'País', 'Conceptos', 'Subtotal', 'Descuentos', 'Total pagado', 'Reembolsado',
            'Moneda', 'Pasarela', 'Método de pago', 'ID de transacción', 'Otras referencias', 'Factura enviada', 'N.º de factura', 'Fecha de la factura',
            'Marcada por', 'Nota',
        ], $bold));

        $lines = [];
        $query->chunk(200, function ($registrations) use ($writer, $book, &$lines) {
            /** @var Registration $r */
            foreach ($registrations as $r) {
                $e = $book->entry($r);
                $party = $e['party'];
                $writer->addRow(Row::fromValues([
                    $this->date($e['paid_at']),
                    '#'.$e['number'],
                    $e['status_label'],
                    $e['edition_year'],
                    $party['name'],
                    $party['company'],
                    $party['document_label'],
                    $party['document_number'],
                    $party['email'],
                    $party['phone'],
                    $party['address'],
                    $party['postcode'],
                    $party['city'],
                    $party['state'],
                    $party['country'],
                    collect($e['lines'])->map(fn ($l) => trim(($l['participant'] ? "{$l['participant']}: " : '').$l['concept']))->implode(' | '),
                    $e['subtotal'],
                    $e['discount'],
                    $e['total'],
                    $e['refunded'],
                    $e['currency'],
                    $e['payment']['gateway'],
                    $e['payment']['title'] ?? '',
                    $e['payment']['transaction_id'] ?? '',
                    collect($e['payment']['references'])->map(fn ($v, $k) => "{$k}: {$v}")->implode(' | '),
                    $e['invoice']['sent'] ? 'Sí' : 'No',
                    $e['invoice']['number'] ?? '',
                    $this->date($e['invoice']['sent_at'], false),
                    $e['invoice']['by'] ?? '',
                    $e['invoice']['note'] ?? '',
                ]));

                foreach ($e['lines'] as $l) {
                    $lines[] = ['#'.$e['number'], $party['name'], $party['document_number'], $l['participant'], $l['document'], $l['concept'], $l['type'], $l['date'] ?? '', $l['price'], $l['discount'], $l['total'], $l['discount_label'] ?? '', $e['currency']];
                }
            }
        });

        $writer->addNewSheetAndMakeItCurrent()->setName('Conceptos');
        $writer->addRow(Row::fromValues(['Pedido', 'Facturar a', 'Documento o NIT', 'Participante', 'Documento del participante', 'Concepto', 'Tipo', 'Fecha', 'Precio', 'Descuento', 'Total', 'Descuento aplicado', 'Moneda'], $bold));
        foreach ($lines as $line) {
            $writer->addRow(Row::fromValues($line));
        }

        $writer->close();

        return $path;
    }

    private function date(?string $iso, bool $withTime = true): string
    {
        return $iso ? Carbon::parse($iso)->setTimezone(CheckIn::TIMEZONE)->format($withTime ? 'Y-m-d H:i' : 'Y-m-d') : '';
    }
}

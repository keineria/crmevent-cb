<?php

namespace App\Services\Campaigns;

/**
 * Audiences ready to use for the fair being sold, written for its year. They are only filters: choosing one copies them
 * into a campaign, where they can be changed.
 */
class AudiencePresets
{
    public function __construct(private FairCalendar $fairs) {}

    /**
     * @return list<array{key: string, group: string, name: string, hint: string, segment: array<string, mixed>}>
     */
    public function all(): array
    {
        $year = $this->fairs->sellingYear();
        $last = $this->fairs->heldYears()[0] ?? null;
        $top20 = Segment::spendSummary()['top20'];

        $presets = [
            ['fieles', 'Fidelidad', 'Fieles: 3 o más ferias', 'Para dar las gracias, ofrecer preventa o pedirles que inviten a alguien.', ['min_visitas' => 3]],
            ['repiten', 'Fidelidad', 'Repiten: 2 o más ferias', 'Ya volvieron al menos una vez.', ['min_visitas' => 2]],
            ['una', 'Fidelidad', 'Fueron una sola vez', "Todavía no compran {$year}. Cuéntales qué hay de nuevo.", ['min_visitas' => 1, 'max_visitas' => 1, 'no_compro' => $year]],
            ['vip', 'Gasto', '20 % que más ha gastado', 'Suma de todas las ferias con valor registrado.', $top20 ? ['gasto_min' => $top20] : null],
            ['cortesias', 'Gasto', 'Solo han ido con cortesía', 'Fueron sin pagar y no son expositores: buen público para un primer descuento.', ['pago' => 'cortesia', 'min_visitas' => 1, 'no_productos' => ['stand']]],
            ['grupos', 'Gasto', 'Compran para otros', 'Pagaron por dos personas o más en un pedido del plugin.', ['grupo' => true]],
            ['volver', "Vender {$year}", "Fueron en {$last} y aún no compran {$year}", 'El público más cercano a comprar.', $last ? ['anios' => [$last], 'no_compro' => $year] : null],
            ['recuperar', "Vender {$year}", "No fueron en {$last}, pero sí antes", "Fueron a otra feria y aún no compran {$year}.", $last ? ['min_visitas' => 1, 'no_anios' => [$last], 'no_compro' => $year] : null],
            ['sin_pagar', "Vender {$year}", "Empezaron la compra {$year} y no pagaron", 'Contactos del CRM con un pedido sin pagar. Úsalo como campaña abierta para recordarles.', ['sin_pagar' => $year]],
            ['nunca', "Vender {$year}", 'Interesados que nunca han comprado', 'Se suscribieron o pidieron información.', ['usuario' => 'suscriptor']],
            ['salidas', 'Servicio favorito', 'Prefieren las salidas', "Aún no compran {$year}. Avísales primero cuando abran los cupos.", ['favorito' => ['salidas'], 'no_compro' => $year]],
            ['talleres', 'Servicio favorito', 'Prefieren los talleres', "Aún no compran {$year}.", ['favorito' => ['talleres'], 'no_compro' => $year]],
            ['ofrecer_salidas', "Ya compraron {$year}", 'Tienen conferencias, les faltan salidas', 'Para ofrecerles los cupos que quedan.', ['compro' => $year, 'edicion_con' => ['conferencias'], 'edicion_sin' => ['salidas']]],
            ['ofrecer_talleres', "Ya compraron {$year}", 'Tienen salidas, les faltan talleres', 'Para completar su programación.', ['compro' => $year, 'edicion_con' => ['salidas'], 'edicion_sin' => ['talleres']]],
            ['primera', "Ya compraron {$year}", 'Será su primera feria', 'Bienvenida: cómo llegar, qué llevar, cómo funciona el QR.', ['compro' => $year, 'max_visitas' => 0]],
            ['fuera', 'Lugar y lectura', 'Viven fuera de Colombia', 'Para hoteles, traslados y correos en inglés.', ['pais' => 'internacional']],
            ['dormidos', 'Lugar y lectura', 'Casi nunca abren los correos', 'Prueba otro asunto o escríbeles menos.', ['max_estrellas' => 1]],
        ];

        return array_values(array_map(
            fn (array $p) => array_combine(['key', 'group', 'name', 'hint', 'segment'], $p),
            array_filter($presets, fn (array $p) => $p[4] !== null),
        ));
    }
}

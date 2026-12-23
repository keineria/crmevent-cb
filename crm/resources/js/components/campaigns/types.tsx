export type CampaignStatus = 'draft' | 'scheduled' | 'sending' | 'paused' | 'sent' | 'cancelled';

export const CAMPAIGN_STATUS: Record<CampaignStatus, { label: string; className: string }> = {
    draft: { label: 'Borrador', className: 'bg-secondary text-secondary-foreground' },
    scheduled: { label: 'Programada', className: 'bg-warning/15 text-warning' },
    sending: { label: 'Enviando', className: 'bg-primary/15 text-primary' },
    paused: { label: 'En pausa', className: 'bg-warning/15 text-warning' },
    sent: { label: 'Enviada', className: 'bg-success/15 text-success' },
    cancelled: { label: 'Cancelada', className: 'bg-destructive/10 text-destructive' },
};

export interface CampaignStats {
    recipients: number;
    sent: number;
    failed: number;
    skipped: number;
    pending: number;
    opened: number;
    clicked: number;
    unsubscribed?: number;
    bounced?: number;
}

export interface Segment {
    tipos?: string[];
    usuario?: string;
    min_visitas?: number;
    max_visitas?: number;
    anios?: number[];
    anios_todos?: boolean;
    no_anios?: number[];
    gasto_min?: number;
    gasto_max?: number;
    gasto_anios?: number[];
    pago?: string;
    productos?: string[];
    favorito?: string[];
    no_productos?: string[];
    compro?: number;
    no_compro?: number;
    sin_pagar?: number;
    edicion_con?: string[];
    edicion_sin?: string[];
    grupo?: boolean;
    actividades?: number[];
    pais?: string;
    paises?: string[];
    departamentos?: string[];
    ciudades?: string[];
    generos?: string[];
    perfiles?: string[];
    idiomas?: string[];
    min_estrellas?: number;
    max_estrellas?: number;
    campana_id?: number;
    campana_accion?: string;
    descanso_dias?: number;
}

/** What /campaigns/segment/count answers. */
export interface SegmentCount {
    count: number;
    /** In the segment but without an email, or unsubscribed. */
    unreachable: number;
    summary: string[];
    finishes_at: string | null;
    people: { id: number; name: string; city: string | null; fairs: number; spent: number | null; favorite: string | null }[];
}

/** The next fair, which campaigns count their dates from. */
export interface Fair {
    year: number;
    start: string;
    end: string;
    days: number;
}

export interface Anchor {
    tipo: 'inicio' | 'fin' | 'actividad';
    anio?: number | null;
    actividad?: number | null;
    dias: number;
    hora: string;
}

export interface Content {
    name: string;
    subject: string;
    preheader: string;
    body: string;
    /** Markdown, or HTML pasted from a template builder. */
    body_format: BodyFormat;
}

export type BodyFormat = 'markdown' | 'html';

/** Share of a total as a whole percentage, or a dash when there is nothing to divide. */
export function percent(part: number, total: number): string {
    return total > 0 ? `${Math.round((part / total) * 100)} %` : '—';
}

export function StatusBadge({ status }: { status: CampaignStatus }) {
    const s = CAMPAIGN_STATUS[status];
    return <span className={`rounded-full px-2 py-0.5 text-xs font-medium whitespace-nowrap ${s.className}`}>{s.label}</span>;
}

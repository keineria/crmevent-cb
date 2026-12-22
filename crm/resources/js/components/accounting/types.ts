export interface Party {
    name: string;
    company: string;
    document_type: string;
    document_number: string;
    document_label: string;
    document_from: 'checkout' | 'participant' | 'edited' | null;
    email: string;
    phone: string;
    address: string;
    postcode: string;
    city: string;
    state: string;
    country: string;
    edited: string[];
    original: Record<string, string>;
    extra: Record<string, string>;
}

export interface Line {
    participant: string;
    document: string;
    concept: string;
    type: string;
    date: string | null;
    price: number;
    discount: number;
    total: number;
    discount_label: string | null;
}

export interface Entry {
    id: number;
    number: string;
    wc_order_id: number;
    status: string;
    status_label: string;
    paid_at: string | null;
    ordered_at: string | null;
    edition_year: number | null;
    currency: string;
    total: number;
    refunded: number;
    subtotal: number;
    discount: number;
    party: Party;
    buyer_contact_id: number | null;
    lines: Line[];
    payment: {
        synced: boolean;
        gateway: string;
        method: string | null;
        title: string | null;
        transaction_id: string | null;
        references: Record<string, string>;
        original: string | null;
        created_via: string | null;
        note: string | null;
        tax_total: number | null;
    };
    invoice: { sent: boolean; sent_at: string | null; by: string | null; number: string | null; note: string | null };
}

/** Texts of the participant portal. The server decides the language (VisitorLanguage) and the visitor can switch it. */
export type Lang = 'es' | 'en';

const es = {
    title: 'Inscritos',
    other: 'Otra consulta',
    switchTo: 'English',
    lookup: {
        title: 'Consulta tu inscripción',
        intro: 'Escribe tu número de documento para ver tus actividades y tu calendario en la feria.',
        document: 'Número de documento',
        placeholder: 'Sin puntos ni espacios',
        submit: 'Consultar',
    },
    people: 'Personas con este documento',
    paid: 'Inscripción pagada',
    details: { document: 'Documento', entity: 'Entidad', shirt: 'Camiseta', meal: 'Alimentación', order: 'Pedido', orders: 'Pedidos' },
    next: 'Lo próximo',
    daysLeft: (days: number) => (days === 0 ? 'hoy' : days === 1 ? 'mañana' : `faltan ${days} días`),
    qrTitle: 'Tu QR de ingreso',
    qrSent: (email: string) => `Lo enviamos a ${email}. Muéstralo en la entrada.`,
    qrSoon: (email: string) => `Llegará a ${email} antes de la feria. Muéstralo en la entrada.`,
    noEmail: 'En la entrada también puedes dar tu número de documento.',
    mine: 'Mis actividades',
    noActivities: 'No tienes actividades activas.',
    arrived: 'Ingresaste',
    wrong: '¿Ves algo incorrecto?',
    writeTo: 'Escríbenos a',
    contactTeam: 'Comunícate con el equipo de registro.',
    today: 'Hoy',
    undated: 'Fecha por confirmar',
    noTime: 'Hora por confirmar',
    add: 'Agregar a Google Calendar',
    addOne: (name: string) => `Agregar ${name} a Google Calendar`,
    activity: 'actividad',
    calendarAdd: 'Agregar a mi calendario',
    calendarLive: 'Se actualiza solo si algo cambia.',
    calendarFile: 'Si algo cambia, agrégalo de nuevo.',
    useGoogle: 'Usar Google Calendar',
    useFile: 'Usar otro calendario',
    data: 'Mis datos',
    types: { conference: 'Conferencia', birding: 'Salida de pajareo', workshop: 'Taller', other: 'Otra actividad' } as Record<string, string>,
    meals: { traditional: 'Tradicional', vegetarian: 'Vegetariana', vegan: 'Vegana' } as Record<string, string>,
};

const en: typeof es = {
    title: 'Registrations',
    other: 'New search',
    switchTo: 'Español',
    lookup: {
        title: 'Check your registration',
        intro: 'Enter your ID or passport number to see your activities and your fair calendar.',
        document: 'ID or passport number',
        placeholder: 'No dots or spaces',
        submit: 'Search',
    },
    people: 'People with this document',
    paid: 'Paid registration',
    details: { document: 'Document', entity: 'Organization', shirt: 'T-shirt', meal: 'Meal', order: 'Order', orders: 'Orders' },
    next: 'Up next',
    daysLeft: (days) => (days === 0 ? 'today' : days === 1 ? 'tomorrow' : `in ${days} days`),
    qrTitle: 'Your entry QR code',
    qrSent: (email) => `We sent it to ${email}. Show it at the entrance.`,
    qrSoon: (email) => `It will arrive at ${email} before the fair. Show it at the entrance.`,
    noEmail: 'You can also give your document number at the entrance.',
    mine: 'My activities',
    noActivities: 'You have no active activities.',
    arrived: 'Checked in',
    wrong: 'Something wrong?',
    writeTo: 'Write to us at',
    contactTeam: 'Contact the registration team.',
    today: 'Today',
    undated: 'Date to be confirmed',
    noTime: 'Time to be confirmed',
    add: 'Add to Google Calendar',
    addOne: (name) => `Add ${name} to Google Calendar`,
    activity: 'activity',
    calendarAdd: 'Add to my calendar',
    calendarLive: 'It updates by itself if anything changes.',
    calendarFile: 'If anything changes, add it again.',
    useGoogle: 'Use Google Calendar',
    useFile: 'Use another calendar',
    data: 'My details',
    types: { conference: 'Conference', birding: 'Birding outing', workshop: 'Workshop', other: 'Other activity' },
    meals: { traditional: 'Traditional', vegetarian: 'Vegetarian', vegan: 'Vegan' },
};

export const PORTAL_TEXTS = { es, en };

const locale = (lang: Lang) => (lang === 'en' ? 'en-US' : 'es-CO');

/** Date formats of the portal, for plain Y-m-d dates read as UTC. */
export function portalDates(lang: Lang) {
    const format = (options: Intl.DateTimeFormatOptions) => new Intl.DateTimeFormat(locale(lang), { ...options, timeZone: 'UTC' });
    const clock = format({ hour: 'numeric', minute: '2-digit', hour12: true });

    return {
        weekday: format({ weekday: 'short' }),
        long: format({ weekday: 'long', day: 'numeric', month: 'long' }),
        month: format({ month: 'short' }),
        /** 04:30 as 4:30 a. m. */
        time: (value: string) => clock.format(new Date(`1970-01-01T${value}:00Z`)),
    };
}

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
    tabs: { registration: 'Mi inscripción', calendar: 'Calendario' },
    paid: 'Inscripción pagada',
    details: { document: 'Documento', entity: 'Entidad', shirt: 'Camiseta', meal: 'Alimentación', order: 'Pedido', orders: 'Pedidos' },
    qrSent: (email: string) => `Tu código QR de ingreso se envió a ${email}.`,
    qrSoon: (email: string) => `Tu código QR de ingreso llegará a ${email} antes de la feria.`,
    noEmail: 'En la entrada también puedes dar tu número de documento.',
    mine: 'Mis actividades',
    noActivities: 'No tienes actividades activas.',
    arrived: 'Ingresaste',
    wrong: '¿Ves algo incorrecto?',
    writeTo: 'Escríbenos a',
    contactTeam: 'Comunícate con el equipo de registro.',
    noDated: 'Aún no tienes actividades con fecha.',
    days: 'Días de la feria',
    noneThisDay: 'No tienes actividades este día.',
    allDay: 'Todo el día',
    add: 'Agregar a Google Calendar',
    addOne: (name: string) => `Agregar ${name} a Google Calendar`,
    activity: 'actividad',
    calendarTitle: 'Lleva tus actividades a tu calendario',
    ics: 'iPhone, Outlook y otros (.ics)',
    calendarNote: 'Si cambia una actividad, Google Calendar se actualiza solo (puede tardar unas horas). Con el archivo .ics, descárgalo de nuevo.',
    types: { conference: 'Conferencia', birding: 'Salida de pajareo', workshop: 'Taller', other: 'Otra actividad' } as Record<string, string>,
    meals: { traditional: 'Tradicional', vegetarian: 'Vegetariana', vegan: 'Vegana' } as Record<string, string>,
};

const en: typeof es = {
    title: 'Registered attendees',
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
    tabs: { registration: 'My registration', calendar: 'Calendar' },
    paid: 'Paid registration',
    details: { document: 'Document', entity: 'Organization', shirt: 'T-shirt', meal: 'Meal', order: 'Order', orders: 'Orders' },
    qrSent: (email) => `Your entry QR code was sent to ${email}.`,
    qrSoon: (email) => `Your entry QR code will be sent to ${email} before the fair.`,
    noEmail: 'You can also give your document number at the entrance.',
    mine: 'My activities',
    noActivities: 'You have no active activities.',
    arrived: 'Checked in',
    wrong: 'Something wrong?',
    writeTo: 'Write to us at',
    contactTeam: 'Contact the registration team.',
    noDated: 'You have no activities with a date yet.',
    days: 'Fair days',
    noneThisDay: 'You have no activities on this day.',
    allDay: 'All day',
    add: 'Add to Google Calendar',
    addOne: (name) => `Add ${name} to Google Calendar`,
    activity: 'activity',
    calendarTitle: 'Add your activities to your calendar',
    ics: 'iPhone, Outlook and others (.ics)',
    calendarNote: 'If an activity changes, Google Calendar updates by itself (it can take a few hours). With the .ics file, download it again.',
    types: { conference: 'Conference', birding: 'Birding outing', workshop: 'Workshop', other: 'Other activity' },
    meals: { traditional: 'Traditional', vegetarian: 'Vegetarian', vegan: 'Vegan' },
};

export const PORTAL_TEXTS = { es, en };

const locale = (lang: Lang) => (lang === 'en' ? 'en-US' : 'es-CO');

/** Date formats of the portal, for plain Y-m-d dates read as UTC. */
export function portalDates(lang: Lang) {
    const format = (options: Intl.DateTimeFormatOptions) => new Intl.DateTimeFormat(locale(lang), { ...options, timeZone: 'UTC' });

    return {
        weekday: format({ weekday: 'short' }),
        long: format({ weekday: 'long', day: 'numeric', month: 'long' }),
        short: format({ weekday: 'short', day: 'numeric', month: 'short' }),
    };
}

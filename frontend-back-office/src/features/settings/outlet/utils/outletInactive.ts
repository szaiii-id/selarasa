/** Backend message for 409 outlet_inactive (inactive outlet mutations). */
export const OUTLET_INACTIVE_MESSAGE = 'outlet_inactive';

export const isOutletInactiveMessage = (message: string | null | undefined): boolean =>
  typeof message === 'string' && message.trim().toLowerCase() === OUTLET_INACTIVE_MESSAGE;

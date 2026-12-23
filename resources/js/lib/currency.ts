import { usePage } from '@inertiajs/react';

export function useCurrencySymbol(): string {
    const currencySymbol = usePage().props.currencySymbol;
    return typeof currencySymbol === 'string' ? currencySymbol : '₹';
}

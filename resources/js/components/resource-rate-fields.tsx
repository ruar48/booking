import { CircleDollarSign } from 'lucide-react';

import { FormSection } from '@/components/form-section';
import InputError from '@/components/input-error';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

export type ResourceRates = {
    hourly_rate: number;
    evening_rate: number | null;
    weekend_hourly_rate: number | null;
    weekend_evening_rate: number | null;
};

type Props = {
    rates: ResourceRates;
    errors: Partial<Record<keyof ResourceRates, string>>;
    onChange: (rates: Partial<ResourceRates>) => void;
};

/**
 * A court's hourly rates, Monday–Friday and Saturday–Sunday. Blank fields fall
 * back the way Resource::dayRate and Resource::eveningRate do.
 */
export function ResourceRateFields({ rates, errors, onChange }: Props) {
    return (
        <FormSection
            icon={CircleDollarSign}
            tone="emerald"
            title="Rate"
            description="Leave Saturday – Sunday blank to charge the same all week."
            contentClassName="grid gap-6 px-5 pb-5 sm:grid-cols-1"
        >
            <fieldset className="grid gap-4">
                <legend className="mb-3 text-sm font-semibold">
                    Monday – Friday
                </legend>
                <RateField
                    id="hourly_rate"
                    label="Hourly rate until 6pm (₱)"
                    value={rates.hourly_rate}
                    error={errors.hourly_rate}
                    onChange={(value) => onChange({ hourly_rate: value ?? 0 })}
                />
                <RateField
                    id="evening_rate"
                    label="Hourly rate from 6pm (₱)"
                    placeholder="Same as the day rate"
                    value={rates.evening_rate}
                    error={errors.evening_rate}
                    onChange={(value) => onChange({ evening_rate: value })}
                />
            </fieldset>

            <fieldset className="grid gap-4">
                <legend className="mb-3 text-sm font-semibold">
                    Saturday – Sunday
                </legend>
                <RateField
                    id="weekend_hourly_rate"
                    label="Hourly rate until 6pm (₱)"
                    placeholder="Same as Monday – Friday"
                    value={rates.weekend_hourly_rate}
                    error={errors.weekend_hourly_rate}
                    onChange={(value) =>
                        onChange({ weekend_hourly_rate: value })
                    }
                />
                <RateField
                    id="weekend_evening_rate"
                    label="Hourly rate from 6pm (₱)"
                    placeholder={
                        rates.weekend_hourly_rate === null
                            ? 'Same as Monday – Friday'
                            : 'Same as the weekend day rate'
                    }
                    value={rates.weekend_evening_rate}
                    error={errors.weekend_evening_rate}
                    onChange={(value) =>
                        onChange({ weekend_evening_rate: value })
                    }
                />
            </fieldset>
        </FormSection>
    );
}

function RateField({
    id,
    label,
    placeholder,
    value,
    error,
    onChange,
}: {
    id: keyof ResourceRates;
    label: string;
    placeholder?: string;
    value: number | null;
    error?: string;
    onChange: (value: number | null) => void;
}) {
    return (
        <div className="grid gap-2">
            <Label htmlFor={id}>{label}</Label>
            <Input
                id={id}
                type="number"
                step="0.01"
                min="0"
                placeholder={placeholder}
                value={value ?? ''}
                onChange={(e) =>
                    onChange(
                        e.target.value === '' ? null : Number(e.target.value),
                    )
                }
            />
            <InputError message={error} />
        </div>
    );
}

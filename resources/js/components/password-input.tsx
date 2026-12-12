import { usePage } from '@inertiajs/react';
import { Eye, EyeOff, WandSparkles } from 'lucide-react';
import type { ComponentProps, Ref } from 'react';
import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Input } from '@/components/ui/input';
import { Progress } from '@/components/ui/progress';
import { evaluatePasswordStrength } from '@/lib/password-strength';
import { cn } from '@/lib/utils';

/**
 * Shared Inertia props every product sends (docs/auth.md#new-password-fields):
 * the text of qiick/laravel-access `PasswordPolicyService::guidance()` and the
 * minimum length of the policy it describes.
 */
type PasswordPolicyPageProps = {
    passwordGuidance: string;
    passwordMinLength: number;
};

type PasswordInputProps = Omit<ComponentProps<'input'>, 'type'> & {
    ref?: Ref<HTMLInputElement>;
    /**
     * The field where the user chooses a new password: adds the length-only
     * strength meter, the policy guidance and `autoComplete="new-password"`.
     * Leave it off for the current password and the confirmation.
     */
    isNewPassword?: boolean;
    /** Adds a button that fills a random password (admin create / reset of another user). */
    hasGenerateButton?: boolean;
    onGenerated?: (password: string) => void;
};

const GENERATED_PASSWORD_LENGTH = 20;
/** No look-alike characters (0/O, 1/l/I), so a password read aloud or copied by hand survives. */
const GENERATED_PASSWORD_ALPHABET =
    'abcdefghijkmnopqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789!@#$%^&*()-_=+[]{}?';

function generateRandomPassword(): string {
    const randomValues = crypto.getRandomValues(
        new Uint32Array(GENERATED_PASSWORD_LENGTH),
    );

    return Array.from(
        randomValues,
        (randomValue) =>
            GENERATED_PASSWORD_ALPHABET[
                randomValue % GENERATED_PASSWORD_ALPHABET.length
            ],
    ).join('');
}

const STRENGTH_METER_COLORS = {
    weak: '[&_[data-slot=progress-indicator]]:bg-destructive',
    medium: '[&_[data-slot=progress-indicator]]:bg-warning',
    strong: '[&_[data-slot=progress-indicator]]:bg-success',
};
const STRENGTH_LABEL_COLORS = {
    weak: 'text-muted-foreground',
    medium: 'text-warning',
    strong: 'text-success',
};

/**
 * The one password field of every qiick product: a show / hide toggle, and on
 * a new-password field (setup, registration, reset, own change, admin create
 * and edit) the length-only strength meter with the server's NIST SP 800-63B-4
 * guidance, so the hint reads the same in every product. The meter is advice;
 * the server's policy decides. Products keep it identical through registry
 * drift, and F52 flags a new-password field that does not use it.
 */
export function PasswordInput({
    className,
    ref,
    isNewPassword = false,
    hasGenerateButton = false,
    onGenerated,
    ...inputProps
}: PasswordInputProps) {
    const { t } = useTranslation();
    const { passwordGuidance, passwordMinLength } =
        usePage<PasswordPolicyPageProps>().props;
    const guidanceId = useId();
    const policyStatusId = useId();
    const [isPasswordVisible, setIsPasswordVisible] = useState(false);
    // Uncontrolled forms (Inertia <Form>) still need the typed value for the meter.
    const [typedValue, setTypedValue] = useState(
        typeof inputProps.defaultValue === 'string'
            ? inputProps.defaultValue
            : '',
    );
    const value =
        typeof inputProps.value === 'string' ? inputProps.value : typedValue;
    const strength = isNewPassword
        ? evaluatePasswordStrength(value, passwordMinLength)
        : null;
    // The stable guidance and, once something is typed, the policy line; the meter itself is visual.
    const describedBy =
        [
            inputProps['aria-describedby'],
            strength ? guidanceId : undefined,
            strength && value !== '' ? policyStatusId : undefined,
        ]
            .filter(Boolean)
            .join(' ') || undefined;

    return (
        <div className="space-y-2">
            <div className="relative">
                <Input
                    autoComplete={isNewPassword ? 'new-password' : undefined}
                    {...inputProps}
                    ref={ref}
                    type={isPasswordVisible ? 'text' : 'password'}
                    className={cn(
                        hasGenerateButton ? 'pr-20' : 'pr-10',
                        className,
                    )}
                    aria-describedby={describedBy}
                    onChange={(event) => {
                        setTypedValue(event.target.value);
                        inputProps.onChange?.(event);
                    }}
                />
                {hasGenerateButton && (
                    <button
                        type="button"
                        onClick={() => onGenerated?.(generateRandomPassword())}
                        disabled={inputProps.disabled}
                        className="absolute inset-y-0 right-10 flex items-center px-2 text-muted-foreground hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:ring-offset-background focus-visible:outline-none"
                        aria-label={t('passwordInput.generate')}
                        title={t('passwordInput.generate')}
                    >
                        <WandSparkles className="size-4" aria-hidden="true" />
                    </button>
                )}
                <button
                    type="button"
                    onClick={() =>
                        setIsPasswordVisible((isVisible) => !isVisible)
                    }
                    disabled={inputProps.disabled}
                    className="absolute inset-y-0 right-0 flex items-center rounded-r-md px-3 text-muted-foreground hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:ring-offset-background focus-visible:outline-none"
                    aria-label={
                        isPasswordVisible
                            ? t('passwordInput.hide')
                            : t('passwordInput.show')
                    }
                >
                    {isPasswordVisible ? (
                        <EyeOff className="size-4" aria-hidden="true" />
                    ) : (
                        <Eye className="size-4" aria-hidden="true" />
                    )}
                </button>
            </div>
            {strength && (
                <div className="space-y-1">
                    <div className="flex items-center justify-between text-xs">
                        <span className="text-muted-foreground">
                            {t('passwordInput.strength')}
                        </span>
                        <span
                            className={cn(
                                'font-medium',
                                STRENGTH_LABEL_COLORS[strength.level],
                            )}
                        >
                            {t(`passwordInput.levels.${strength.level}`)}
                        </span>
                    </div>
                    <Progress
                        value={strength.progress}
                        aria-hidden="true"
                        className={cn(
                            'h-1.5 bg-muted',
                            STRENGTH_METER_COLORS[strength.level],
                        )}
                    />
                    <p
                        id={guidanceId}
                        className="text-xs text-muted-foreground"
                    >
                        {passwordGuidance}
                    </p>
                    <p
                        id={policyStatusId}
                        aria-live="polite"
                        className={cn(
                            'text-xs',
                            strength.meetsPolicy
                                ? 'text-success'
                                : 'text-muted-foreground',
                        )}
                    >
                        {value === ''
                            ? null
                            : strength.meetsPolicy
                              ? t('passwordInput.meetsPolicy')
                              : t('passwordInput.belowPolicy')}
                    </p>
                </div>
            )}
        </div>
    );
}

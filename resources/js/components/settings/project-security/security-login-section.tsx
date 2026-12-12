import type { Dispatch, SetStateAction } from 'react';
import { useTranslation } from 'react-i18next';
import Heading from '@/components/heading';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldGroup,
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import type { SecurityFormState } from '@/components/settings/project-security/security-form-state';

/**
 * Sign-in security: the password rule (length only, NIST SP 800-63B-4) with the opt-in
 * breach check, the login attempt limit and the two-factor requirement.
 */
export function SecurityLoginSection({
    form,
    setForm,
    errors,
}: {
    form: SecurityFormState;
    setForm: Dispatch<SetStateAction<SecurityFormState>>;
    errors: Record<string, string | undefined>;
}) {
    const { t } = useTranslation();

    return (
        <div className="space-y-6">
            <Heading
                variant="small"
                title={t('settings.project.securityTitle')}
                description={t('settings.project.securityDescription')}
            />

            <FieldGroup className="gap-6">
                <Field data-invalid={errors.breach_check ? true : undefined}>
                    <FieldLabel>
                        {t('settings.project.passwordPolicy')}
                    </FieldLabel>
                    <FieldDescription id="password-policy-hint">
                        {t(
                            'settings.project.passwordPolicies.strong.description',
                        )}
                    </FieldDescription>
                    <div className="flex items-center gap-3">
                        <Checkbox
                            id="breach_check"
                            checked={form.breach_check}
                            onCheckedChange={(checked) =>
                                setForm((current) => ({
                                    ...current,
                                    breach_check: checked === true,
                                }))
                            }
                            aria-invalid={
                                errors.breach_check ? true : undefined
                            }
                            aria-describedby={
                                errors.breach_check
                                    ? 'breach-check-error'
                                    : 'breach-check-hint'
                            }
                        />
                        <FieldLabel htmlFor="breach_check">
                            {t('settings.project.breachCheck')}
                        </FieldLabel>
                    </div>
                    <FieldDescription id="breach-check-hint" className="pl-8">
                        {t('settings.project.breachCheckHint')}
                    </FieldDescription>
                    <FieldError id="breach-check-error">
                        {errors.breach_check}
                    </FieldError>
                </Field>

                <Field
                    data-invalid={errors.login_max_attempts ? true : undefined}
                >
                    <FieldLabel htmlFor="login_max_attempts">
                        {t('settings.project.loginMaxAttempts')}
                    </FieldLabel>
                    <Input
                        id="login_max_attempts"
                        name="login_max_attempts"
                        type="number"
                        min={1}
                        max={100}
                        value={form.login_max_attempts}
                        onChange={(event) =>
                            setForm((current) => ({
                                ...current,
                                login_max_attempts: Number(event.target.value),
                            }))
                        }
                        aria-invalid={
                            errors.login_max_attempts ? true : undefined
                        }
                        aria-describedby={
                            errors.login_max_attempts
                                ? 'login-max-attempts-error'
                                : undefined
                        }
                    />
                    <FieldError id="login-max-attempts-error">
                        {errors.login_max_attempts}
                    </FieldError>
                </Field>

                <Field
                    data-invalid={errors.two_factor_required ? true : undefined}
                >
                    <div className="flex items-center gap-3">
                        <Checkbox
                            id="two_factor_required"
                            checked={form.two_factor_required}
                            onCheckedChange={(checked) =>
                                setForm((current) => ({
                                    ...current,
                                    two_factor_required: checked === true,
                                }))
                            }
                            aria-invalid={
                                errors.two_factor_required ? true : undefined
                            }
                            aria-describedby={
                                errors.two_factor_required
                                    ? 'two-factor-required-error'
                                    : 'two-factor-required-hint'
                            }
                        />
                        <FieldLabel htmlFor="two_factor_required">
                            {t('settings.project.twoFactorRequired')}
                        </FieldLabel>
                    </div>
                    <FieldDescription
                        id="two-factor-required-hint"
                        className="pl-8"
                    >
                        {t('settings.project.twoFactorRequiredHint')}
                    </FieldDescription>
                    <FieldError id="two-factor-required-error">
                        {errors.two_factor_required}
                    </FieldError>
                </Field>
            </FieldGroup>
        </div>
    );
}

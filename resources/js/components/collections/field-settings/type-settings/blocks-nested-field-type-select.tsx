import { useTranslation } from 'react-i18next';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import {
    fieldTypeLabel,
    fieldTypeSupportsTranslatable,
    parseBlocksFieldSettings,
} from '@/lib/collection-field-types';
import type { BlocksTypeDefinition } from '@/lib/collection-field-types';

type NestedField = BlocksTypeDefinition['fields'][number];

type BlocksNestedFieldTypeSelectProps = {
    field: NestedField;
    fieldIndex: number;
    allowedTypes: readonly string[];
    fields: NestedField[];
    onFieldsChange: (fields: NestedField[]) => void;
};

/**
 * Type picker for one nested field inside a blocks type. Lives beside the
 * editor so that file stays under the size tripwire after the F50 Select swap.
 */
export function BlocksNestedFieldTypeSelect({
    field,
    fieldIndex,
    allowedTypes,
    fields,
    onFieldsChange,
}: BlocksNestedFieldTypeSelectProps) {
    const { t } = useTranslation();

    return (
        <Select
            value={field.type}
            onValueChange={(type) => {
                onFieldsChange(
                    fields.map((entry, index) =>
                        index === fieldIndex
                            ? {
                                  ...entry,
                                  type,
                                  translatable: fieldTypeSupportsTranslatable(
                                      type,
                                  )
                                      ? entry.translatable
                                      : false,
                                  settings:
                                      type === 'blocks'
                                          ? {
                                                block_types:
                                                    parseBlocksFieldSettings(
                                                        entry.settings,
                                                    ).blockTypes,
                                            }
                                          : {},
                              }
                            : entry,
                    ),
                );
            }}
        >
            <SelectTrigger className="w-full">
                <SelectValue />
            </SelectTrigger>
            <SelectContent>
                {allowedTypes.map((type) => (
                    <SelectItem key={type} value={type}>
                        {fieldTypeLabel(type, t)}
                    </SelectItem>
                ))}
            </SelectContent>
        </Select>
    );
}

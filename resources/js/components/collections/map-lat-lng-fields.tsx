import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import type { MapLatLng } from '@/lib/map-geometry';

type MapLatLngFieldsProps = {
    idPrefix: string;
    isMulti: boolean;
    positions: MapLatLng[];
    readonly: boolean;
    onUpdatePosition: (index: number, key: 'lat' | 'lng', raw: string) => void;
    onRemovePosition: (index: number) => void;
    onAddPosition: () => void;
};

/**
 * Editable latitude / longitude inputs beside the map picker (KI-06).
 * Keeps coordinate entry keyboard-reachable without relying on the Leaflet canvas.
 */
export function MapLatLngFields({
    idPrefix,
    isMulti,
    positions,
    readonly,
    onUpdatePosition,
    onRemovePosition,
    onAddPosition,
}: MapLatLngFieldsProps) {
    const { t } = useTranslation();

    if (isMulti) {
        return (
            <div className="space-y-3">
                {positions.map((position, index) => (
                    <div
                        key={`${idPrefix}-pt-${index}`}
                        className="grid gap-3 sm:grid-cols-[1fr_1fr_auto]"
                    >
                        <div className="grid gap-2">
                            <Label htmlFor={`${idPrefix}_lat_${index}`}>
                                {t('collections.map.latitudeN', {
                                    n: index + 1,
                                })}
                            </Label>
                            <Input
                                id={`${idPrefix}_lat_${index}`}
                                type="number"
                                step="any"
                                min={-90}
                                max={90}
                                value={
                                    Number.isFinite(position.lat)
                                        ? position.lat
                                        : ''
                                }
                                readOnly={readonly}
                                onChange={(event) =>
                                    onUpdatePosition(
                                        index,
                                        'lat',
                                        event.target.value,
                                    )
                                }
                            />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor={`${idPrefix}_lng_${index}`}>
                                {t('collections.map.longitudeN', {
                                    n: index + 1,
                                })}
                            </Label>
                            <Input
                                id={`${idPrefix}_lng_${index}`}
                                type="number"
                                step="any"
                                min={-180}
                                max={180}
                                value={
                                    Number.isFinite(position.lng)
                                        ? position.lng
                                        : ''
                                }
                                readOnly={readonly}
                                onChange={(event) =>
                                    onUpdatePosition(
                                        index,
                                        'lng',
                                        event.target.value,
                                    )
                                }
                            />
                        </div>
                        {!readonly ? (
                            <div className="flex items-end">
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={() => onRemovePosition(index)}
                                >
                                    {t('collections.map.remove')}
                                </Button>
                            </div>
                        ) : null}
                    </div>
                ))}
                {!readonly ? (
                    <Button
                        type="button"
                        variant="outline"
                        onClick={onAddPosition}
                    >
                        {t('collections.map.addPoint')}
                    </Button>
                ) : null}
            </div>
        );
    }

    return (
        <div className="grid gap-3 sm:grid-cols-2">
            <div className="grid gap-2">
                <Label htmlFor={`${idPrefix}_lat`}>
                    {t('collections.map.latitude')}
                </Label>
                <Input
                    id={`${idPrefix}_lat`}
                    type="number"
                    step="any"
                    min={-90}
                    max={90}
                    value={
                        positions[0] && Number.isFinite(positions[0].lat)
                            ? positions[0].lat
                            : ''
                    }
                    readOnly={readonly}
                    onChange={(event) =>
                        onUpdatePosition(0, 'lat', event.target.value)
                    }
                />
            </div>
            <div className="grid gap-2">
                <Label htmlFor={`${idPrefix}_lng`}>
                    {t('collections.map.longitude')}
                </Label>
                <Input
                    id={`${idPrefix}_lng`}
                    type="number"
                    step="any"
                    min={-180}
                    max={180}
                    value={
                        positions[0] && Number.isFinite(positions[0].lng)
                            ? positions[0].lng
                            : ''
                    }
                    readOnly={readonly}
                    onChange={(event) =>
                        onUpdatePosition(0, 'lng', event.target.value)
                    }
                />
            </div>
        </div>
    );
}

import type { ProfileVisibilityLevel } from '@/api';
import Icon from '@/shared/components/Icon';
import { levelStatement, levelText } from './visibilityLevels';
import './fieldVisibility.css';

/** Who sees a field, where the reader has nothing to choose. */
export default function VisibilityStatement({
    level,
    own,
}: {
    level: ProfileVisibilityLevel;
    own: boolean;
}) {
    return (
        <p className="field-visibility field-visibility--fixed">
            <Icon name={levelText(level).icon} />
            {levelStatement(level, own)}
        </p>
    );
}

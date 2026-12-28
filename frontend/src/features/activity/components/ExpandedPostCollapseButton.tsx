import { __ } from '@/shared/i18n/wordpress';
import { Button } from '@/shared/components/ui';

type ExpandedPostCollapseButtonProps = {
    onCollapse: () => void;
};

export default function ExpandedPostCollapseButton({
    onCollapse,
}: ExpandedPostCollapseButtonProps) {
    return (
        <div className="mb-3 flex justify-end">
            <Button
                onClick={onCollapse}
                className="expanded-post-collapse"
                size="compact"
                icon="compress"
                label={__('Collapse', 'iarf-network')}
            />
        </div>
    );
}

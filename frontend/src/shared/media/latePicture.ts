import { toast } from '@/shared/feedback';
import { __ } from '@/shared/i18n/wordpress';

/** For a picture whose upload ended after its text or form was sent, emptied or closed. */
export const warnOfLatePicture = () =>
    toast.warning(__('A picture arrived too late and was not added.', 'iarf-network'));

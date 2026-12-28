import { siMessenger, siSignal, siTelegram, siWhatsapp, type SimpleIcon } from 'simple-icons';
import BrandMark from '@/shared/components/BrandMark';
import { isProfileAppName, type ProfileAppName } from './profileContactApps';

const MARKS: Record<ProfileAppName, SimpleIcon> = {
    WhatsApp: siWhatsapp,
    Signal: siSignal,
    Telegram: siTelegram,
    Messenger: siMessenger,
};

/** Apps a member can be reached on. Plain names: a phone number alone does not open a chat. */
export default function ProfileAppAvailability({ apps }: { apps: string[] }) {
    return (
        <span className="flex flex-wrap gap-x-4 gap-y-1">
            {apps.map((app) => (
                <span key={app} className="inline-flex items-center gap-1.5">
                    {isProfileAppName(app) && <BrandMark icon={MARKS[app]} />}
                    {app}
                </span>
            ))}
        </span>
    );
}

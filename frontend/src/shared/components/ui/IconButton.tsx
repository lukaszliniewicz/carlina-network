import Button, { type IarfButtonProps } from './Button';

export interface IarfIconButtonProps extends Omit<IarfButtonProps, 'label' | 'iconOnly'> {
    'aria-label': string;
}

export default function IconButton(props: IarfIconButtonProps) {
    return <Button {...props} iconOnly />;
}

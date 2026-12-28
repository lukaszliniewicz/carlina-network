// The first set-up shows the name and the colour while they are being chosen. Without this script it works the same.
(() => {
    const field = (key) => document.getElementById(`setup-${key}`);
    const name = field('name');
    const shortName = field('short_name');
    const colour = field('theme_color');
    if (!name || !shortName || !colour) return;

    const show = (key, text) =>
        document.querySelectorAll(`[data-shows="${key}"]`).forEach((place) => {
            place.textContent = text;
        });
    // As IARF_First_Setup::ink() decides it.
    const ink = (value) => {
        const light = [0.2126, 0.7152, 0.0722].reduce((sum, weight, index) => {
            const part = parseInt(value.slice(1 + index * 2, 3 + index * 2), 16) / 255;
            return sum + weight * (part <= 0.04045 ? part / 12.92 : ((part + 0.055) / 1.055) ** 2.4);
        }, 0);
        return light > 0.179 ? '#000000' : '#ffffff';
    };
    const update = () => {
        const full = name.value.trim() || name.placeholder;
        shortName.placeholder = full;
        show('name', full);
        show('short_name', shortName.value.trim() || full);
        document.body.style.setProperty('--own', colour.value);
        document.body.style.setProperty('--on-own', ink(colour.value));
    };
    [name, shortName, colour].forEach((input) => input.addEventListener('input', update));
    update();
})();

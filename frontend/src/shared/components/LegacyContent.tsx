import React, { useEffect, useRef } from 'react';

export default function LegacyContent() {
    const containerRef = useRef<HTMLDivElement>(null);

    useEffect(() => {
        // 1. Identify the container BuddyPress uses for content
        // Standard BP templates use #buddypress. We look for the main wrapper.
        const source = document.getElementById('buddypress');

        if (source && containerRef.current) {
            // 2. Move the DOM Node
            // appendingChild moves the node from its original location (Theme Footer/Content)
            // into our React Reference (Inside the Group View).
            // Event listeners attached to these nodes (jQuery) usually persist.
            containerRef.current.appendChild(source);

            // 3. Make visible
            // We loop through children to ensure we trigger the CSS fade-in
            Array.from(source.children).forEach((child) => {
                // Double check we aren't showing the header we wanted hidden
                if (child.id !== 'item-header' && child.id !== 'object-nav') {
                    child.classList.add('iarf-legacy-content-active');
                }
            });
        }

        // No cleanup required: When navigating away to a React tab,
        // the DOM node is destroyed with the component, which is fine
        // because returning to a legacy tab forces a full page reload anyway.
    }, []);

    return (
        <div className="legacy-content-container w-full min-h-[300px]">
            {/* 
         This div is the target. 
         PHP content will be physically moved inside here. 
       */}
            <div ref={containerRef} className="bp-legacy-injection" />
        </div>
    );
}

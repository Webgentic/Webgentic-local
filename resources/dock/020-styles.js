    /* In this part: How the button, the window and the bars look. */
    /* ----------------------------------------------------------------- drawing -- */

    var WIDTH = 440;
    var host = document.createElement('div');
    host.setAttribute('data-webgentic', 'dock');
    // A shadow root keeps the website's styles off the button and the drawer, and ours off the
    // website. It is open, not closed: closing it would not stop the page's own scripts (they
    // run in the same page and could replace attachShadow), and an open root can be tested.
    // What protects the interface is the frame's separate origin, not this.
    var root = host.attachShadow ? host.attachShadow({ mode: 'open' }) : host;

    // One light blue for the main action on the near-black bars, the W on black for the button.
    // The drawer follows the system's dark setting.
    var FONT = '-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,"Helvetica Neue",Arial,sans-serif';
    // One window: a pill while it is closed, and as tall as what is in it while it is open, unless
    // somebody gave it a size (035-place.js). It is the interface's own paper (--bg in app.css) and
    // lies this far in from the edges. `SPRING` is how it moves from one size to the next: just past, and back.
    var GAP = 12;
    var PAPER = '#F8F7F4';
    var SPRING = 'linear(0,.06 4%,.24 10%,.62 22%,.84 32%,.95 42%,1.006 54%,1.012 64%,1.004 80%,1)';
    // The colours of the W, going round. The angle has to be known to the document itself: a
    // shadow root cannot name one.
    var RING = 'content:"";position:absolute;pointer-events:none;border-radius:inherit;'
        + 'background:conic-gradient(from var(--webgentic-turn,0deg),transparent 0 46%,#6fcbdd 58%,#8377da 70%,#e19abb 80%,#f5cda0 89%,transparent 97%);'
        + '-webkit-mask:linear-gradient(#000 0 0) content-box,linear-gradient(#000 0 0);-webkit-mask-composite:xor;'
        + 'mask:linear-gradient(#000 0 0) content-box exclude,linear-gradient(#000 0 0);';

    try {
        window.CSS.registerProperty({ name: '--webgentic-turn', syntax: '<angle>', inherits: false, initialValue: '0deg' });
    } catch (e) { /* named already, or an older browser: the ring stands still */ }

    var LIFT = '0 0 0 1px rgba(17,18,20,.08),0 2px 6px rgba(17,18,20,.05),0 24px 60px -18px rgba(17,18,20,.34)';
    var css = ''
        // `all` leaves the direction of the writing as the page has it.
        + ':host{all:initial;direction:ltr}'
        + '*{box-sizing:border-box}'
        + '.launch{position:fixed;right:20px;bottom:20px;z-index:2147483646;display:inline-flex;align-items:center;gap:11px;touch-action:none;'
        + 'height:56px;padding:0 20px 0 9px;border:0;border-radius:28px;background:' + PAPER + ';color:#171717;font:600 15px/1 ' + FONT + ';white-space:nowrap;'
        + 'cursor:pointer;box-shadow:' + LIFT + '}'
        // The W stands in the middle of its tile, with room round it.
        + '.launch .tile{flex:none;display:block;width:38px;height:38px;border-radius:50%;background:#0B0C0D}'
        + '@media (max-width:700px){.launch{width:56px;padding:0;justify-content:center}.launch .says{display:none}.launch .tile{width:44px;height:44px}}'
        // Two rings: one shows on any page.
        + '.launch:focus-visible{outline:3px solid #171717;box-shadow:0 0 0 6px #fff}'
        + '.launch svg{display:block;width:100%;height:100%}'
        // The dot: how many drafts wait, or bare when a reply is in.
        + '.launch .note{position:absolute;top:-6px;right:-3px;min-width:24px;height:24px;padding:0 6px;border:2px solid #fff;'
        + 'border-radius:12px;background:#C22F2F;color:#fff;font:700 13px/20px ' + FONT + ';text-align:center}'
        + '.launch .note:empty{min-width:14px;height:14px;padding:0;background:#f59e0b;border-color:#fff}'
        + '.launch[hidden],.launch .note[hidden]{display:none}'
        + '.launch.busy::after{' + RING + 'inset:-2px;padding:3px}'
        // Beside it, when something came while it was closed: one line in a bubble.
        + '.say{position:fixed;right:20px;bottom:88px;z-index:2147483646;display:none;max-width:min(290px,calc(100vw - 40px));padding:12px 17px;border:0;'
        + 'border-radius:20px 20px 6px 20px;background:#fff;color:#171717;font:500 15px/21px ' + FONT + ';text-align:left;text-wrap:balance;cursor:pointer;box-shadow:' + LIFT + '}'
        + '.say.on{display:block}.say:focus-visible{outline:3px solid #171717;box-shadow:0 0 0 6px #fff}'
        // The mark moves, never the edge.
        + '@media (prefers-reduced-motion:no-preference){.launch svg{transition:transform 320ms cubic-bezier(.3,1.6,.5,1)}'
        + '.launch:hover svg{transform:scale(1.12)}.launch:active svg{transform:scale(.9)}'
        + '.launch.busy::after,.panel.busy::after{animation:wgl-turns 2.6s linear infinite}'
        + '.say.on{animation:wgl-say 420ms ' + SPRING + ';transform-origin:92% 100%}}'
        + '@keyframes wgl-turns{to{--webgentic-turn:360deg}}'
        + '@keyframes wgl-say{from{opacity:0;transform:scale(.7) translateY(12px)}}'
        + '.device{position:fixed;inset:0;z-index:2147483647;display:none;flex-direction:column;align-items:center;gap:12px;'
        + 'padding:12px;background:rgba(10,10,10,.82);font:400 14px/20px ' + FONT + ';color:#f2f2f2}'
        + '.device.on{display:flex}'
        + '.device .tools{display:flex;align-items:center;gap:12px;flex-wrap:wrap;justify-content:center;padding:6px 8px;'
        + 'border:1px solid #383838;border-radius:14px;background:#171717}'
        + '.device .tools button{display:inline-flex;align-items:center;gap:8px;min-height:44px;padding:0 14px;border:1px solid #5a5a5a;'
        + 'border-radius:10px;background:#262626;color:#f2f2f2;font:500 14px/1 ' + FONT + ';cursor:pointer;white-space:nowrap}'
        + '.device .tools button svg{width:18px;height:18px}'
        + '.device .tools button:hover{background:#333}'
        + '.device .seg{display:inline-flex;gap:2px;padding:3px;border:1px solid #333;border-radius:12px;background:#0d0d0d}'
        + '.device .seg button{min-height:38px;padding:0 12px;border:0;border-radius:9px;background:transparent;color:#d4d4d4}'
        + '.device .seg button[aria-pressed="true"]{background:#f2f2f2;color:#171717;font-weight:600}'
        + '.device .tools button:focus-visible{outline:3px solid #A0E1F7;outline-offset:2px}'
        + '.device .size{color:#c7c7c7;font-variant-numeric:tabular-nums}'
        + '.device .screen{flex:1 1 auto;min-height:0;border:10px solid #262626;border-radius:22px;background:#fff;overflow:hidden;'
        + 'box-shadow:0 16px 40px rgba(0,0,0,.4)}'
        + '.device iframe{width:100%;height:100%}'
        + '.device .blocked{max-width:420px;margin:0;text-align:center}'
        // Closed, it is cut to the pill, so that it opens out of it and draws back into it.
        + '.panel{--full:calc(100vh - ' + 2 * GAP + 'px);position:fixed;right:var(--right,' + GAP + 'px);bottom:var(--bottom,' + GAP + 'px);z-index:2147483647;width:' + WIDTH + 'px;'
        + 'height:min(var(--tall,480px),var(--full),var(--most,820px));max-width:calc(100vw - ' + 2 * GAP + 'px);background:' + PAPER + ';border-radius:26px;'
        + 'opacity:0;clip-path:inset(calc(100% - 64px) 8px 8px calc(100% - 178px) round 28px);visibility:hidden;'
        + 'transition:clip-path 260ms cubic-bezier(.4,0,.2,1),opacity 120ms linear 140ms,visibility 0s linear 260ms,height 520ms ' + SPRING + ',width 520ms ' + SPRING + ',right 520ms ' + SPRING + ',bottom 520ms ' + SPRING + '}'
        + '.panel.open{opacity:1;clip-path:inset(-90px round 110px);visibility:visible;box-shadow:' + LIFT + ';'
        + 'transition:clip-path 560ms cubic-bezier(.22,1,.36,1),opacity 90ms linear,visibility 0s,height 520ms ' + SPRING + ',width 520ms ' + SPRING + ',right 520ms ' + SPRING + ',bottom 520ms ' + SPRING + '}'
        + '.panel.sizing{transition:none}'
        // Let go of in the middle of the page, there is no button beside it to draw back into.
        + '.panel.free:not(.open){clip-path:inset(0 round 26px)}'
        // At the left: the button, its bubble and what the window opens out of, and the bars on the page at the right.
        + ':host([data-side="left"]) .launch{left:20px;right:auto}:host([data-side="left"]) .say{left:20px;right:auto;border-radius:20px 20px 20px 6px;transform-origin:8% 100%}'
        + ':host([data-side="left"]) .panel:not(.open):not(.free){clip-path:inset(calc(100% - 64px) calc(100% - 178px) 8px 8px round 28px)}'
        // Beside the page, and under a report: as tall as the browser's window.
        + '.panel.side,.panel.wide{height:var(--full)}'
        // Something is being made or published: the colours go round the whole window.
        + '.panel.busy::after{' + RING + 'inset:0;padding:3px;z-index:2}'
        + '.panel.busy.open:not(.wide){box-shadow:0 0 44px -6px rgba(127,170,242,.5),' + LIFT + '}'
        // The large before and after: the same window, in the middle of the page, and the page dim behind it.
        + '.panel.large{--wide:min(1240px,calc(100vw - 80px));width:var(--wide) !important;height:min(calc(100vh - 64px),calc(var(--wide) * .68));'
        + 'right:calc((100vw - var(--wide)) / 2);bottom:calc((100vh - min(calc(100vh - 64px),calc(var(--wide) * .68))) / 2)}'
        + '.panel.large~.bar{display:none !important}'
        + '.veil{position:fixed;inset:0;z-index:2147483646;background:rgba(10,16,20,.55);opacity:0;visibility:hidden;transition:opacity 300ms ease-out,visibility 0s linear 300ms}'
        + '.veil.on{opacity:1;visibility:visible;transition-delay:0s}'
        // Published: light goes up the page once.
        + '.rise{position:fixed;left:0;right:0;bottom:-50vh;height:50vh;z-index:2147483640;pointer-events:none;opacity:0;'
        + 'background:linear-gradient(transparent,rgba(160,225,247,.55) 45%,rgba(255,255,255,.75) 50%,rgba(201,184,245,.35) 58%,transparent)}'
        + '@media (prefers-reduced-motion:no-preference){.rise.on{animation:wgl-rise 1100ms cubic-bezier(.3,.1,.3,1)}}'
        + '@keyframes wgl-rise{0%{opacity:1;transform:none}100%{opacity:1;transform:translateY(-155vh)}}'
        // A report beside the drawer. It covers the page and does not push it, and the width the
        // person chose is left as it is: hence !important, over the inline width.
        + '.panel.wide{width:min(1180px,calc(100vw - 120px)) !important;right:var(--report-right,' + GAP + 'px);bottom:' + GAP + 'px;background:none;box-shadow:none}'
        + '.panel.wide iframe{background:none}'
        // The sheet the report lies on. It comes and goes in one movement, behind the drawer, which
        // stands still; the report moves with it (the report's own styles). Nothing waits for it.
        + '.panel::before{content:"";box-sizing:border-box;position:absolute;top:0;right:0;bottom:0;z-index:-1;width:min(1180px,calc(100vw - 120px));'
        + 'background:' + PAPER + ';border-radius:inherit;box-shadow:' + LIFT + ';pointer-events:none;'
        + 'opacity:0;visibility:hidden;transform:translateX(24px);transition:opacity 200ms ease-out,transform 200ms ease-out,visibility 0s linear 200ms}'
        + ':host([data-side="left"]) .panel::before{right:auto;left:0;transform:translateX(-24px)}'
        + '.panel.wide::before,:host([data-side="left"]) .panel.wide::before{opacity:1;visibility:visible;transform:none;transition-delay:0s}'
        + '@media (max-width:1179px){.panel.wide,.panel::before{width:calc(100vw - ' + 2 * GAP + 'px) !important}}'
        + '@media (max-width:700px){.panel{--full:calc(100vh - 28px);right:8px;bottom:8px;width:calc(100vw - 16px);max-width:calc(100vw - 16px)}'
        + '.panel.wide,.panel.large{--full:100vh;right:0;bottom:0;width:100vw !important;max-width:none;height:var(--full);border-radius:0}.panel::before{width:100vw !important}}'
        // The bars of a phone's browser come and go: where the browser knows the height that is left, that.
        + '@supports (height:100dvh){.panel{--full:calc(100dvh - ' + 2 * GAP + 'px)}'
        + '@media (max-width:700px){.panel{--full:calc(100dvh - 28px)}.panel.wide,.panel.large{--full:100dvh}}}'
        // Where it is taken hold of: the free part of its head, and its edges and corners.
        + '.mover{position:absolute;z-index:3;cursor:grab;touch-action:none;border-radius:12px}.mover[hidden]{display:none}'
        + '.panel.moving,.panel.moving .mover{cursor:grabbing}.panel.moving{box-shadow:0 0 0 1px rgba(17,18,20,.1),0 34px 80px -16px rgba(17,18,20,.5)}'
        + '.grip{position:absolute;z-index:3;top:3px;left:50%;width:72px;height:10px;margin-left:-36px;cursor:grab;touch-action:none}'
        + '.grip::before{content:"";position:absolute;left:18px;top:3px;width:36px;height:4px;border-radius:2px;background:rgba(127,134,140,.5);transition:background 120ms}'
        + '.mover:hover~.grip::before,.grip:hover::before,.panel.moving .grip::before{background:rgba(127,134,140,.95)}'
        + '.mover:focus-visible{outline:3px solid #1A5F7A;outline-offset:-6px}'
        + '.edge{position:absolute;z-index:3;touch-action:none}'
        + '.edge.n,.edge.s{left:22px;right:22px;height:11px;cursor:ns-resize}.edge.e,.edge.w{top:22px;bottom:22px;width:11px;cursor:ew-resize}'
        + '.edge.n{top:-7px}.edge.s{bottom:-7px}.edge.e{right:-7px}.edge.w{left:-7px}'
        + '.edge.ne,.edge.se,.edge.sw,.edge.nw{width:26px;height:26px;z-index:4}.edge.ne,.edge.sw{cursor:nesw-resize}.edge.nw,.edge.se{cursor:nwse-resize}'
        + '.edge.nw{left:-8px;top:-8px}.edge.ne{right:-8px;top:-8px}.edge.sw{left:-8px;bottom:-8px}.edge.se{right:-8px;bottom:-8px}'
        // A short bar in the middle of the edge under the pointer, and a curve round the corner that
        // faces the page while the pointer is over the window: it says that the window can be pulled.
        + '.edge::after{content:"";position:absolute;border-radius:3px;background:#1A5F7A;opacity:0;transition:opacity 120ms linear}'
        + '.edge.e::after,.edge.w::after{top:50%;left:3px;width:4px;height:56px;margin-top:-28px}.edge.n::after,.edge.s::after{left:50%;top:3px;width:56px;height:4px;margin-left:-28px}'
        + '.edge.ne::after,.edge.se::after,.edge.sw::after,.edge.nw::after{inset:0;border:4px solid #1A5F7A;background:none;border-radius:33px}'
        + '.edge.nw::after{border-right:0;border-bottom:0;border-radius:33px 0 0}.edge.ne::after{border-left:0;border-bottom:0;border-radius:0 33px 0 0}'
        + '.edge.sw::after{border-right:0;border-top:0;border-radius:0 0 0 33px}.edge.se::after{border-left:0;border-top:0;border-radius:0 0 33px}'
        + '.edge:hover::after,.edge.held::after{opacity:1}'
        + '.edge.nw::after,:host([data-side="left"]) .edge.ne::after{border-color:#8a8a8a}.panel:hover .edge.nw::after,:host([data-side="left"]) .panel:hover .edge.ne::after{opacity:.55}:host([data-side="left"]) .panel .edge.nw:not(:hover):not(.held)::after{opacity:0}'
        + '.panel .edge.nw:hover::after,.panel .edge.nw.held::after,:host([data-side="left"]) .panel .edge.ne:hover::after,:host([data-side="left"]) .panel .edge.ne.held::after{border-color:#1A5F7A;opacity:1}'
        // At a side only the edge that faces the page can be pulled, and it shows its bar.
        + '.panel.side .edge{display:none}.panel.side .edge.w{display:block}:host([data-side="left"]) .panel.side .edge.w{display:none}:host([data-side="left"]) .panel.side .edge.e{display:block}'
        + '.panel.side .edge:not(:hover):not(.held)::after{background:#8a8a8a;opacity:.55}'
        // Wider for a finger.
        + '@media (pointer:coarse){.edge.n,.edge.s{height:22px}.edge.e,.edge.w{width:22px}.edge.n{top:-16px}.edge.s{bottom:-16px}.edge.e{right:-16px}.edge.w{left:-16px}.edge.n::after{top:12px}.edge.s::after{top:6px}.edge.w::after{left:12px}.edge.e::after{left:6px}}'
        + '.panel.wide>.edge,.panel.large>.edge,.panel.wide>.mover,.panel.large>.mover,.panel.wide>.grip,.panel.large>.grip,.panel.picking>.edge{display:none !important}'
        // Where it goes when it is let go at the side.
        + '.zone{position:fixed;top:' + GAP + 'px;bottom:' + GAP + 'px;z-index:2147483646;display:none;border:2px solid #1A5F7A;border-radius:26px;background:rgba(160,225,247,.32);pointer-events:none}'
        + '.zone.on{display:block}.zone.left{left:' + GAP + 'px}.zone.right{right:' + GAP + 'px}'
        + '.panel.sizing iframe{pointer-events:none}'
        + '@media (max-width:700px){.edge{display:none}}'
        + '.bar button[aria-pressed="true"],.bar button[aria-pressed="true"]:hover{background:#f2f2f2;color:#171717;border-color:#f2f2f2}'
        + '.peek{visibility:hidden}'
        // While pointing or editing, the drawer steps aside and the page has the whole window.
        + '.panel.picking{transform:translateX(var(--away,calc(100% + ' + 2 * GAP + 'px)));visibility:hidden;transition:transform 320ms cubic-bezier(.22,1,.36,1),visibility 0s 320ms}'
        + 'iframe{display:block;width:100%;height:100%;border:0;background:#fff}.panel iframe{border-radius:inherit;background:' + PAPER + '}'
        + '@media (prefers-color-scheme: dark){.panel,.panel::before,.panel iframe,.launch{background:#131517}.launch{color:#f2f2f2}.launch .tile{box-shadow:0 0 0 1px rgba(255,255,255,.16)}.launch,.say{box-shadow:0 0 0 1px rgba(255,255,255,.14),0 24px 64px -16px rgba(0,0,0,.7)}.say{background:#1d2023;color:#f2f2f2}.panel.open:not(.wide),.panel.wide::before{box-shadow:0 0 0 1px rgba(255,255,255,.12),0 24px 64px -16px rgba(0,0,0,.7)}iframe{background:#131517}'
        // The same scheme on both sides, or the browser paints a sheet of its own under the wide report.
        + '.panel iframe{color-scheme:dark}}'
        + '.box{position:fixed;z-index:2147483645;pointer-events:none;border:2px solid #0B7FAB;border-radius:6px;'
        + 'background:rgba(11,127,171,.10);box-shadow:0 0 0 1px #fff;display:none}'
        + '.box.point{background:none;z-index:2147483644}'
        + '.hint{position:fixed;left:50%;top:16px;transform:translateX(-50%);z-index:2147483647;max-width:calc(100vw - 32px);'
        + 'padding:6px 6px 6px 16px;border:1px solid #3d3d3d;border-radius:12px;background:#141618;color:#f2f2f2;'
        + 'align-items:center;gap:12px;box-shadow:0 10px 28px rgba(0,0,0,.22);font:500 14px/20px ' + FONT + ';display:none}'
        + '.hint.on{display:flex}'
        + '.hint.low{top:auto;bottom:16px}'
        + '.hint button{flex:none;white-space:nowrap}.hint span{text-wrap:balance}'
        + '.hint button,.bar button{min-height:44px;padding:0 16px;border:1px solid #757575;border-radius:10px;background:#262626;'
        + 'color:#f2f2f2;font:500 14px/1 ' + FONT + ';cursor:pointer}'
        + '.hint button:hover,.bar button:hover{background:#363636}'
        + '.hint button:focus-visible,.bar button:focus-visible{outline:3px solid #A0E1F7;outline-offset:2px}'
        // The bar of a draft shown on the page: one row. Draft or Live page, what is shown, and
        // More, which opens a second row with the rarer tools (sizes, the changed parts and
        // stopping the preview).
        + '.bar{position:fixed;left:16px;bottom:16px;z-index:2147483646;display:none;flex-direction:column;'
        + 'width:max-content;max-width:min(1000px,calc(100vw - 32px));border:1px solid #383838;border-radius:16px;'
        + 'background:#141618;color:#f2f2f2;box-shadow:0 14px 36px rgba(0,0,0,.30),0 2px 6px rgba(0,0,0,.20);font:400 14px/20px ' + FONT + '}'
        + '.bar.on{display:flex}'
        + '.bar .head{display:flex;align-items:center;gap:12px;padding:12px 12px 12px 14px}'
        + '.bar .badge{flex:0 0 auto;display:flex;align-items:center;justify-content:center;width:40px;height:40px;border-radius:12px;'
        + 'background:#262626;color:#A0E1F7}'
        + '.bar .badge svg{width:22px;height:22px}'
        + '.bar.live .badge{color:#fbbf24}'
        + '.bar p{margin:0;flex:1 1 auto;min-width:0}'
        + '.bar .title{display:block;max-width:520px;overflow:hidden;white-space:nowrap;text-overflow:ellipsis;font-weight:600;color:#fff;font-size:15px}'
        + '.bar .state{display:block;color:#c7c7c7}'
        + '.bar.live .state{color:#fde68a}'
        + '.bar .tools{display:flex;align-items:center;flex-wrap:wrap;gap:10px 24px;padding:10px 14px 12px;border-top:1px solid #2c2c2c}'
        + '.bar .tools[hidden]{display:none}'
        + '.bar .more-tools[aria-expanded="true"]{background:#262626}.bar .more-tools[aria-expanded="true"] svg{transform:rotate(180deg)}'
        + '.bar .group{display:flex;align-items:center;gap:8px}'
        + '.bar .group[hidden],.bar button[hidden]{display:none}'
        + '.bar .name{color:#bdbdbd;font-size:13px}.bar .version .name{display:none}'
        + '.bar button.tick[aria-pressed],.bar button.tick[aria-pressed]:hover{background:#262626;color:#f2f2f2;border-color:#5a5a5a;font-weight:500}'
        + '.bar button.tick[aria-pressed="true"] svg{color:#A0E1F7}'
        + '.bar .seg{display:inline-flex;gap:2px;padding:3px;border:1px solid #333;border-radius:12px;background:#0d0d0d}'
        + '.bar button{display:inline-flex;align-items:center;gap:8px;white-space:nowrap;padding:0 14px}'
        + '.bar button svg{width:18px;height:18px;flex:0 0 auto}'
        + '.bar .seg button{min-height:38px;padding:0 12px;border:0;border-radius:9px;background:transparent;color:#d4d4d4}'
        + '.bar .seg button:hover{background:#262626;color:#fff}'
        + '.bar .seg button[aria-pressed="true"],.bar .seg button[aria-pressed="true"]:hover{background:#f2f2f2;color:#171717;font-weight:600}'
        + '.bar button.quiet{border-color:transparent;background:transparent}'
        + '.bar button.quiet:hover{background:#262626}'
        + '.bar button.solid{background:#A0E1F7;border-color:#A0E1F7;color:#0B2F3F;font-weight:600}'
        + '.bar button.solid:hover{background:#C0ECFB}'
        // A phone: the bar is as wide as the screen, the two ways out share a row under the
        // words, and the sizes go (the phone is already a phone).
        + '@media (max-width:700px){.bar{left:8px;bottom:8px;width:calc(100vw - 16px);max-width:calc(100vw - 16px)}'
        + '.bar .head{flex-wrap:wrap;gap:8px 10px;padding:12px}.bar p{flex:1 1 calc(100% - 52px)}'
        + '.bar .title{max-width:none;white-space:normal}.bar .head button{flex:1 1 auto;justify-content:center;padding:0 10px}'
        + '.bar .sizes,.bar .name{display:none}.bar .tools{gap:8px;padding:10px 12px 12px}'
        + '.bar .tools .group{flex:1 1 auto}.bar .tools .group button{flex:1 1 auto;justify-content:center}}'
        // The dark hairline keeps the light ring to be seen on a white page.
        + '.mark{position:fixed;z-index:2147483644;pointer-events:none;border:2px solid #A0E1F7;border-radius:12px;'
        + 'box-shadow:0 0 0 1px rgba(11,127,171,.75),0 0 0 7px rgba(160,225,247,.32);transition:opacity 400ms ease-out}'
        + '.mark.flash{animation:wgl-flash 1.2s ease-out 2}'
        + '@keyframes wgl-flash{0%{box-shadow:0 0 0 0 rgba(11,127,171,.45)}100%{box-shadow:0 0 0 14px rgba(11,127,171,0)}}'
        + '@media (prefers-reduced-motion: reduce){.panel,.panel.open,.panel.picking,.panel::before,.veil{transition:none}.mark{transition:none}.mark.flash{animation:none}}'
        + '.hint.edit{top:auto;bottom:16px;left:auto;right:16px;transform:none;width:max-content;max-width:min(640px,calc(100vw - 520px))}'
        + '@media (max-width:1100px){.hint.edit{top:12px;bottom:auto;left:12px;right:12px;width:auto;max-width:none}'
        // On a small screen the bar keeps off the page's own header and menu. While somebody types
        // it goes to the top, where the keyboard does not cover it.
        + '.hint.edit.foot{top:auto;bottom:12px}.hint.edit.foot.short{left:auto;padding:6px}.hint.edit.foot.short span{display:none}}'
        + '.hint button.solid{background:#A0E1F7;border-color:#A0E1F7;color:#0B2F3F;font-weight:600}'
        + '.hint button.solid:hover{background:#C0ECFB}'
        + '.editbox{position:fixed;z-index:2147483645;pointer-events:none;border:2px solid #16a34a;border-radius:8px;'
        + 'box-shadow:0 0 0 1px #fff,0 0 0 5px rgba(22,163,74,.18);display:none}'
        + '.tray{position:fixed;left:16px;bottom:16px;z-index:2147483646;display:none;flex-direction:column;gap:10px;'
        + 'width:min(440px,calc(100vw - 32px));max-height:min(64vh,560px);overflow:auto;padding:14px 16px;border:1px solid #3d3d3d;'
        + 'border-radius:14px;background:#141618;color:#f2f2f2;box-shadow:0 10px 28px rgba(0,0,0,.24);font:400 14px/20px ' + FONT + '}'
        + '.tray.on{display:flex}'
        + '.tray .top{display:flex;align-items:center;justify-content:space-between;gap:10px}'
        + '.tray .body{display:flex;flex-direction:column;gap:10px}'
        + '.tray.folded .body{display:none}'
        + '.tray h2{margin:0;font:600 16px/22px ' + FONT + ';color:#fff}'
        + '.tray p{margin:0}'
        + '.tray .muted{color:#c7c7c7}'
        + '.tray ul{margin:0;padding:0;list-style:none;display:flex;flex-direction:column;gap:8px}'
        + '.tray li{display:flex;align-items:center;justify-content:space-between;gap:10px}'
        + '.tray .words{min-width:0;overflow-wrap:anywhere}'
        + '.tray .why{display:block;margin-top:2px;color:#fca5a5;font-size:13px;line-height:18px}'
        + '.tray .status:empty{display:none}'
        + '.tray .status.bad{color:#fca5a5;font-weight:600}'
        + '.tray .row{display:flex;gap:8px;flex-wrap:wrap}'
        + '.tray button{min-height:44px;padding:0 14px;border:1px solid #757575;border-radius:10px;background:#262626;'
        + 'color:#f2f2f2;font:500 14px/1 ' + FONT + ';cursor:pointer;flex:0 0 auto}'
        + '.tray button.small{min-height:36px;padding:0 12px}'
        + '.tray button:hover{background:#363636}'
        + '.tray button.solid{background:#A0E1F7;border-color:#A0E1F7;color:#0B2F3F;font-weight:600}'
        + '.tray button.solid:hover{background:#C0ECFB}'
        + '.tray button:disabled{opacity:.55;cursor:default}'
        + '.tray button:focus-visible{outline:3px solid #A0E1F7;outline-offset:2px}'
        + '.work{position:fixed;z-index:2147483644;pointer-events:none;border:2px solid #A0E1F7;border-radius:12px;'
        + 'box-shadow:0 0 0 1px rgba(11,127,171,.75),0 0 0 7px rgba(160,225,247,.32);display:none}'
        + '.work.on{display:block}'
        + '.work span{position:absolute;left:0;top:-32px;padding:5px 10px;border-radius:8px;background:#0e7490;color:#fff;'
        + 'font:600 13px/20px ' + FONT + ';white-space:nowrap;box-shadow:0 4px 12px rgba(0,0,0,.18)}'
        + '.work.below span{top:auto;bottom:-32px}'
        + '.work.moved{animation:wgl-work .2s ease-out}'
        + '@keyframes wgl-work{0%{opacity:0;transform:scale(1.03)}}'
        + '@media (prefers-reduced-motion: reduce){.work.moved{animation:none}}'
        + '@media (min-width:701px){:host([data-side="left"]) .bar,:host([data-side="left"]) .tray{left:auto;right:16px}}'
        + '@media (min-width:1101px){:host([data-side="left"]) .hint.edit{right:auto;left:16px}}'
        + '@media (max-width:700px){.tray{left:8px;bottom:8px;width:calc(100vw - 16px)}}'
        // Next and Back in the bar, over the changes of a job. Last, so that its rules win.
        /* wgl:walk-bar:start */
        + '.bar .walk{display:flex;align-items:center;gap:4px;flex:0 0 auto}.bar .walk[hidden]{display:none}'
        + '.bar .walk .place{min-width:44px;text-align:center;white-space:nowrap;color:#f2f2f2;font-variant-numeric:tabular-nums}'
        + '.bar .walk button{gap:4px;padding:0 12px;transition:opacity 180ms ease-out}'
        + '.bar .walk .step-back svg{transform:rotate(90deg)}.bar .walk .step-next svg{transform:rotate(-90deg)}'
        + '.bar .walk button[aria-disabled="true"],.bar .walk button[aria-disabled="true"]:hover{opacity:.55;background:#262626;cursor:default}'
        // A phone: beside Draft and Live page, so that the bar is no taller for it. The arrows stand
        // on both sides of the count, and keep their names for a screen reader.
        + '@media (max-width:700px){.bar .version{order:-2}.bar .walk{order:-1;margin-left:auto}.bar .head .walk button{flex:0 0 auto;min-width:44px;padding:0}'
        + '.bar .walk button span{display:none}}'
        + '@media (prefers-reduced-motion: reduce){.bar .walk button{transition:none}}'
        /* wgl:walk-bar:end */
        ;

    var style = document.createElement('style');
    style.textContent = css;
    root.appendChild(style);

    var launch = document.createElement('button');
    launch.type = 'button';
    launch.className = 'launch';
    launch.setAttribute('aria-expanded', 'false');
    launch.setAttribute('aria-controls', 'webgentic-panel');
    // The product's own mark (View::icon).
    launch.innerHTML = '<span class="tile"><svg viewBox="21.15 22.55 365 365" aria-hidden="true"><defs><linearGradient id="wgl-w" x1="0" y1=".1" x2="1" y2=".75"><stop offset="0" stop-color="#D9C7CF"/><stop offset=".16" stop-color="#A9CCE6"/><stop offset=".32" stop-color="#D3E6E8"/><stop offset=".48" stop-color="#B9EBDD"/><stop offset=".6" stop-color="#6FCBDD"/><stop offset=".74" stop-color="#8377DA"/><stop offset=".86" stop-color="#E19ABB"/><stop offset="1" stop-color="#F5CDA0"/></linearGradient></defs>'
        + '<path fill="url(#wgl-w)" stroke="none" d="M94.2 132.9h46.3v19.3L98 174.2l-2.6-30.4zM225.4 132.9l5.9 90.1 37.4-90.1h44.4l-66.3 144.3h-47l-6.5-86.3-37.3 85.6-47.1-.5-7.8-87.7 40.8-28.3 2.5 64.4 40.4-91.5z"/></svg></span>';
    var note = document.createElement('span');
    note.className = 'note';
    note.hidden = true;
    note.setAttribute('aria-hidden', 'true');
    // What it is for, or what a request is doing. A screen reader hears its name (showBadge) instead.
    var launchSays = document.createElement('span');
    launchSays.className = 'says';
    launchSays.setAttribute('aria-hidden', 'true');
    launch.append(launchSays);
    launch.title = label || 'Edit with AI';
    launch.setAttribute('aria-label', label || 'Edit with AI');
    launch.append(note);

    function readBadge() {
        try {
            var badge = JSON.parse(read('local', KEY_BADGE) || '{}');

            return badge && typeof badge === 'object' ? badge : {};
        } catch (e) {
            return {};
        }
    }


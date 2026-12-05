import { PageFlip } from '../PageFlip.js';

import { FlipDirection } from '../Flip/Flip.js';
import { Page, PageOrientation } from '../Page/Page.js';
import { SizeType } from '../Settings.js';
export var Orientation = /*#__PURE__*/ function(Orientation) {
    Orientation["PORTRAIT"] = "portrait";
    Orientation["LANDSCAPE"] = "landscape";
    return Orientation;
}({});
export class Render {
    setting;
    app;
    leftPage = null;
    rightPage = null;
    flippingPage = null;
    bottomPage = null;
    direction = null;
    orientation = null;
    shadow = null;
    animation = null;
    pageRect = null;
    boundsRect = null;
    timer = 0;
    safari = false;
    constructor(app, setting){
        this.setting = setting;
        this.app = app;
        const regex = new RegExp('Version\\/[\\d\\.]+.*Safari/');
        this.safari = regex.exec(window.navigator.userAgent) !== null;
    }
    render(timer) {
        if (this.animation !== null) {
            const frameIndex = Math.round((timer - this.animation.startedAt) / this.animation.durationFrame);
            if (frameIndex < this.animation.frames.length) {
                this.animation.frames[frameIndex]();
            } else {
                this.animation.onAnimateEnd();
                this.animation = null;
            }
        }
        this.timer = timer;
        this.drawFrame();
    }
    start() {
        this.update();
        const loop = (timer)=>{
            const el = this.app.getUI() && this.app.getUI().getDistElement();
            if (el && !el.isConnected) return; // book removed: stop the loop
            if (!el || el.offsetParent !== null) this.render(timer); // skip drawing while hidden
            requestAnimationFrame(loop);
        };
        requestAnimationFrame(loop);
    }
    startAnimation(frames, duration, onAnimateEnd) {
        this.finishAnimation();
        this.animation = {
            frames,
            duration,
            durationFrame: duration / frames.length,
            onAnimateEnd,
            startedAt: this.timer
        };
    }
    finishAnimation() {
        if (this.animation !== null) {
            this.animation.frames[this.animation.frames.length - 1]();
            if (this.animation.onAnimateEnd !== null) {
                this.animation.onAnimateEnd();
            }
        }
        this.animation = null;
    }
    update() {
        this.boundsRect = null;
        const orientation = this.calculateBoundsRect();
        if (this.orientation !== orientation) {
            this.orientation = orientation;
            this.app.updateOrientation(orientation);
        }
    }
    calculateBoundsRect() {
        let orientation = "landscape";
        const blockWidth = this.getBlockWidth();
        const middlePoint = {
            x: blockWidth / 2,
            y: this.getBlockHeight() / 2
        };
        const ratio = this.setting.width / this.setting.height;
        let pageWidth = this.setting.width;
        let pageHeight = this.setting.height;
        let left = middlePoint.x - pageWidth;
        if (this.setting.size === SizeType.STRETCH) {
            if (blockWidth < this.setting.minWidth * 2 && this.app.getSettings().usePortrait) orientation = "portrait";
            pageWidth = orientation === "portrait" ? this.getBlockWidth() : this.getBlockWidth() / 2;
            if (pageWidth > this.setting.maxWidth) pageWidth = this.setting.maxWidth;
            pageHeight = pageWidth / ratio;
            if (pageHeight > this.getBlockHeight()) {
                pageHeight = this.getBlockHeight();
                pageWidth = pageHeight * ratio;
            }
            left = orientation === "portrait" ? middlePoint.x - pageWidth / 2 - pageWidth : middlePoint.x - pageWidth;
        } else {
            if (blockWidth < pageWidth * 2) {
                if (this.app.getSettings().usePortrait) {
                    orientation = "portrait";
                    left = middlePoint.x - pageWidth / 2 - pageWidth;
                }
            }
        }
        this.boundsRect = {
            left,
            top: middlePoint.y - pageHeight / 2,
            width: pageWidth * 2,
            height: pageHeight,
            pageWidth: pageWidth
        };
        return orientation;
    }
    setShadowData(pos, angle, progress, direction) {
        if (!this.app.getSettings().drawShadow) return;
        const maxShadowOpacity = 100 * this.getSettings().maxShadowOpacity;
        this.shadow = {
            pos,
            angle,
            width: this.getRect().pageWidth * 3 / 4 * progress / 100,
            opacity: (100 - progress) * maxShadowOpacity / 100 / 100,
            direction,
            progress: progress * 2
        };
    }
    clearShadow() {
        this.shadow = null;
    }
    getBlockWidth() {
        return this.app.getUI().getDistElement().offsetWidth;
    }
    getBlockHeight() {
        return this.app.getUI().getDistElement().offsetHeight;
    }
    getDirection() {
        return this.direction;
    }
    getRect() {
        if (this.boundsRect === null) this.calculateBoundsRect();
        return this.boundsRect;
    }
    getSettings() {
        return this.app.getSettings();
    }
    getOrientation() {
        return this.orientation;
    }
    setPageRect(pageRect) {
        this.pageRect = pageRect;
    }
    setDirection(direction) {
        this.direction = direction;
    }
    setRightPage(page) {
        if (page !== null) page.setOrientation(PageOrientation.RIGHT);
        this.rightPage = page;
    }
    setLeftPage(page) {
        if (page !== null) page.setOrientation(PageOrientation.LEFT);
        this.leftPage = page;
    }
    setBottomPage(page) {
        if (page !== null) page.setOrientation(this.direction === FlipDirection.BACK ? PageOrientation.LEFT : PageOrientation.RIGHT);
        this.bottomPage = page;
    }
    setFlippingPage(page) {
        if (page !== null) page.setOrientation(this.direction === FlipDirection.FORWARD && this.orientation !== "portrait" ? PageOrientation.LEFT : PageOrientation.RIGHT);
        this.flippingPage = page;
    }
    convertToBook(pos) {
        const rect = this.getRect();
        return {
            x: pos.x - rect.left,
            y: pos.y - rect.top
        };
    }
    isSafari() {
        return this.safari;
    }
    convertToPage(pos, direction) {
        if (!direction) direction = this.direction;
        const rect = this.getRect();
        const x = direction === FlipDirection.FORWARD ? pos.x - rect.left - rect.width / 2 : rect.width / 2 - pos.x + rect.left;
        return {
            x,
            y: pos.y - rect.top
        };
    }
    convertToGlobal(pos, direction) {
        if (!direction) direction = this.direction;
        if (pos == null) return null;
        const rect = this.getRect();
        const x = direction === FlipDirection.FORWARD ? pos.x + rect.left + rect.width / 2 : rect.width / 2 - pos.x + rect.left;
        return {
            x,
            y: pos.y + rect.top
        };
    }
    convertRectToGlobal(rect, direction) {
        if (!direction) direction = this.direction;
        return {
            topLeft: this.convertToGlobal(rect.topLeft, direction),
            topRight: this.convertToGlobal(rect.topRight, direction),
            bottomLeft: this.convertToGlobal(rect.bottomLeft, direction),
            bottomRight: this.convertToGlobal(rect.bottomRight, direction)
        };
    }
}

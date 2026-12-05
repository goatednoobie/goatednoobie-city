import { Orientation, Render } from '../Render/Render.js';
import { PageFlip } from '../PageFlip.js';
import { Helper } from '../Helper.js';

import { FlipCalculation } from './FlipCalculation.js';
import { Page, PageDensity } from '../Page/Page.js';
export var FlipDirection = /*#__PURE__*/ function(FlipDirection) {
    FlipDirection[FlipDirection["FORWARD"] = 0] = "FORWARD";
    FlipDirection[FlipDirection["BACK"] = 1] = "BACK";
    return FlipDirection;
}({});
export var FlipCorner = /*#__PURE__*/ function(FlipCorner) {
    FlipCorner["TOP"] = "top";
    FlipCorner["BOTTOM"] = "bottom";
    return FlipCorner;
}({});
export var FlippingState = /*#__PURE__*/ function(FlippingState) {
    FlippingState["USER_FOLD"] = "user_fold";
    FlippingState["FOLD_CORNER"] = "fold_corner";
    FlippingState["FLIPPING"] = "flipping";
    FlippingState["READ"] = "read";
    return FlippingState;
}({});
export class Flip {
    render;
    app;
    flippingPage = null;
    bottomPage = null;
    calc = null;
    state = "read";
    constructor(render, app){
        this.render = render;
        this.app = app;
    }
    fold(globalPos) {
        this.setState("user_fold");
        if (this.calc === null) this.start(globalPos);
        this.do(this.render.convertToPage(globalPos));
    }
    flip(globalPos) {
        if (this.app.getSettings().disableFlipByClick && !this.isPointOnCorners(globalPos)) return;
        if (this.calc !== null) this.render.finishAnimation();
        if (!this.start(globalPos)) return;
        const rect = this.getBoundsRect();
        this.setState("flipping");
        const topMargins = rect.height / 10;
        const yStart = this.calc.getCorner() === "bottom" ? rect.height - topMargins : topMargins;
        const yDest = this.calc.getCorner() === "bottom" ? rect.height : 0;
        this.calc.calc({
            x: rect.pageWidth - topMargins,
            y: yStart
        });
        this.animateFlippingTo({
            x: rect.pageWidth - topMargins,
            y: yStart
        }, {
            x: -rect.pageWidth,
            y: yDest
        }, true);
    }
    start(globalPos) {
        this.reset();
        const bookPos = this.render.convertToBook(globalPos);
        const rect = this.getBoundsRect();
        const direction = this.getDirectionByPoint(bookPos);
        const flipCorner = bookPos.y >= rect.height / 2 ? "bottom" : "top";
        if (!this.checkDirection(direction)) return false;
        try {
            this.flippingPage = this.app.getPageCollection().getFlippingPage(direction);
            this.bottomPage = this.app.getPageCollection().getBottomPage(direction);
            if (this.render.getOrientation() === Orientation.LANDSCAPE) {
                if (direction === 1) {
                    const nextPage = this.app.getPageCollection().nextBy(this.flippingPage);
                    if (nextPage !== null) {
                        if (this.flippingPage.getDensity() !== nextPage.getDensity()) {
                            this.flippingPage.setDrawingDensity(PageDensity.HARD);
                            nextPage.setDrawingDensity(PageDensity.HARD);
                        }
                    }
                } else {
                    const prevPage = this.app.getPageCollection().prevBy(this.flippingPage);
                    if (prevPage !== null) {
                        if (this.flippingPage.getDensity() !== prevPage.getDensity()) {
                            this.flippingPage.setDrawingDensity(PageDensity.HARD);
                            prevPage.setDrawingDensity(PageDensity.HARD);
                        }
                    }
                }
            }
            this.render.setDirection(direction);
            this.calc = new FlipCalculation(direction, flipCorner, rect.pageWidth.toString(10), rect.height.toString(10));
            return true;
        } catch (e) {
            return false;
        }
    }
    do(pagePos) {
        if (this.calc === null) return;
        if (this.calc.calc(pagePos)) {
            const progress = this.calc.getFlippingProgress();
            this.bottomPage.setArea(this.calc.getBottomClipArea());
            this.bottomPage.setPosition(this.calc.getBottomPagePosition());
            this.bottomPage.setAngle(0);
            this.bottomPage.setHardAngle(0);
            this.flippingPage.setArea(this.calc.getFlippingClipArea());
            this.flippingPage.setPosition(this.calc.getActiveCorner());
            this.flippingPage.setAngle(this.calc.getAngle());
            if (this.calc.getDirection() === 0) {
                this.flippingPage.setHardAngle(90 * (200 - progress * 2) / 100);
            } else {
                this.flippingPage.setHardAngle(-90 * (200 - progress * 2) / 100);
            }
            this.render.setPageRect(this.calc.getRect());
            this.render.setBottomPage(this.bottomPage);
            this.render.setFlippingPage(this.flippingPage);
            this.render.setShadowData(this.calc.getShadowStartPoint(), this.calc.getShadowAngle(), progress, this.calc.getDirection());
        }
    }
    flipToPage(page, corner) {
        const current = this.app.getPageCollection().getCurrentSpreadIndex();
        const next = this.app.getPageCollection().getSpreadIndexByPage(page);
        try {
            if (next > current) {
                this.app.getPageCollection().setCurrentSpreadIndex(next - 1);
                this.flipNext(corner);
            }
            if (next < current) {
                this.app.getPageCollection().setCurrentSpreadIndex(next + 1);
                this.flipPrev(corner);
            }
        } catch (e) {}
    }
    flipNext(corner) {
        this.flip({
            x: this.render.getRect().left + this.render.getRect().pageWidth * 2 - 10,
            y: corner === "top" ? 1 : this.render.getRect().height - 2
        });
    }
    flipPrev(corner) {
        this.flip({
            x: 10,
            y: corner === "top" ? 1 : this.render.getRect().height - 2
        });
    }
    stopMove() {
        if (this.calc === null) return;
        const pos = this.calc.getPosition();
        const rect = this.getBoundsRect();
        const y = this.calc.getCorner() === "bottom" ? rect.height : 0;
        if (pos.x <= 0) this.animateFlippingTo(pos, {
            x: -rect.pageWidth,
            y
        }, true);
        else this.animateFlippingTo(pos, {
            x: rect.pageWidth,
            y
        }, false);
    }
    showCorner(globalPos) {
        if (!this.checkState("read", "fold_corner")) return;
        const rect = this.getBoundsRect();
        const pageWidth = rect.pageWidth;
        if (this.isPointOnCorners(globalPos)) {
            if (this.calc === null) {
                if (!this.start(globalPos)) return;
                this.setState("fold_corner");
                this.calc.calc({
                    x: pageWidth - 1,
                    y: 1
                });
                const fixedCornerSize = 50;
                const yStart = this.calc.getCorner() === "bottom" ? rect.height - 1 : 1;
                const yDest = this.calc.getCorner() === "bottom" ? rect.height - fixedCornerSize : fixedCornerSize;
                this.animateFlippingTo({
                    x: pageWidth - 1,
                    y: yStart
                }, {
                    x: pageWidth - fixedCornerSize,
                    y: yDest
                }, false, false);
            } else {
                this.do(this.render.convertToPage(globalPos));
            }
        } else {
            this.setState("read");
            this.render.finishAnimation();
            this.stopMove();
        }
    }
    animateFlippingTo(start, dest, isTurned, needReset = true) {
        const points = Helper.GetCordsFromTwoPoint(start, dest);
        const frames = [];
        for (const p of points)frames.push(()=>this.do(p));
        const duration = this.getAnimationDuration(points.length);
        this.render.startAnimation(frames, duration, ()=>{
            if (!this.calc) return;
            if (isTurned) {
                if (this.calc.getDirection() === 1) this.app.turnToPrevPage();
                else this.app.turnToNextPage();
            }
            if (needReset) {
                this.render.setBottomPage(null);
                this.render.setFlippingPage(null);
                this.render.clearShadow();
                this.setState("read");
                this.reset();
            }
        });
    }
    getCalculation() {
        return this.calc;
    }
    getState() {
        return this.state;
    }
    setState(newState) {
        if (this.state !== newState) {
            this.app.updateState(newState);
            this.state = newState;
        }
    }
    getDirectionByPoint(touchPos) {
        const rect = this.getBoundsRect();
        if (this.render.getOrientation() === Orientation.PORTRAIT) {
            if (touchPos.x - rect.pageWidth <= rect.width / 5) {
                return 1;
            }
        } else if (touchPos.x < rect.width / 2) {
            return 1;
        }
        return 0;
    }
    getAnimationDuration(size) {
        const defaultTime = this.app.getSettings().flippingTime;
        if (size >= 1000) return defaultTime;
        return size / 1000 * defaultTime;
    }
    checkDirection(direction) {
        if (direction === 0) return this.app.getCurrentPageIndex() < this.app.getPageCount() - 1;
        return this.app.getCurrentPageIndex() >= 1;
    }
    reset() {
        this.calc = null;
        this.flippingPage = null;
        this.bottomPage = null;
    }
    getBoundsRect() {
        return this.render.getRect();
    }
    checkState(...states) {
        for (const state of states){
            if (this.state === state) return true;
        }
        return false;
    }
    isPointOnCorners(globalPos) {
        const rect = this.getBoundsRect();
        const pageWidth = rect.pageWidth;
        const operatingDistance = Math.sqrt(Math.pow(pageWidth, 2) + Math.pow(rect.height, 2)) / 5;
        const bookPos = this.render.convertToBook(globalPos);
        return bookPos.x > 0 && bookPos.y > 0 && bookPos.x < rect.width && bookPos.y < rect.height && (bookPos.x < operatingDistance || bookPos.x > rect.width - operatingDistance) && (bookPos.y < operatingDistance || bookPos.y > rect.height - operatingDistance);
    }
}

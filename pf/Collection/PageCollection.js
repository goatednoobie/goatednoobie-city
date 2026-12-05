import { Orientation, Render } from '../Render/Render.js';
import { Page, PageDensity } from '../Page/Page.js';
import { PageFlip } from '../PageFlip.js';
import { FlipDirection } from '../Flip/Flip.js';
export class PageCollection {
    app;
    render;
    isShowCover;
    pages = [];
    currentPageIndex = 0;
    currentSpreadIndex = 0;
    landscapeSpread = [];
    portraitSpread = [];
    constructor(app, render){
        this.render = render;
        this.app = app;
        this.currentPageIndex = 0;
        this.isShowCover = this.app.getSettings().showCover;
    }
    destroy() {
        this.pages = [];
    }
    createSpread() {
        this.landscapeSpread = [];
        this.portraitSpread = [];
        for(let i = 0; i < this.pages.length; i++){
            this.portraitSpread.push([
                i
            ]);
        }
        let start = 0;
        if (this.isShowCover) {
            this.pages[0].setDensity(PageDensity.HARD);
            this.landscapeSpread.push([
                start
            ]);
            start++;
        }
        for(let i = start; i < this.pages.length; i += 2){
            if (i < this.pages.length - 1) this.landscapeSpread.push([
                i,
                i + 1
            ]);
            else {
                this.landscapeSpread.push([
                    i
                ]);
                this.pages[i].setDensity(PageDensity.HARD);
            }
        }
    }
    getSpread() {
        return this.render.getOrientation() === Orientation.LANDSCAPE ? this.landscapeSpread : this.portraitSpread;
    }
    getSpreadIndexByPage(pageNum) {
        const spread = this.getSpread();
        for(let i = 0; i < spread.length; i++)if (pageNum === spread[i][0] || pageNum === spread[i][1]) return i;
        return null;
    }
    getPageCount() {
        return this.pages.length;
    }
    getPages() {
        return this.pages;
    }
    getPage(pageIndex) {
        if (pageIndex >= 0 && pageIndex < this.pages.length) {
            return this.pages[pageIndex];
        }
        throw new Error('Invalid page number');
    }
    nextBy(current) {
        const idx = this.pages.indexOf(current);
        if (idx < this.pages.length - 1) return this.pages[idx + 1];
        return null;
    }
    prevBy(current) {
        const idx = this.pages.indexOf(current);
        if (idx > 0) return this.pages[idx - 1];
        return null;
    }
    getFlippingPage(direction) {
        const current = this.currentSpreadIndex;
        if (this.render.getOrientation() === Orientation.PORTRAIT) {
            return direction === FlipDirection.FORWARD ? this.pages[current].newTemporaryCopy() : this.pages[current - 1];
        } else {
            const spread = direction === FlipDirection.FORWARD ? this.getSpread()[current + 1] : this.getSpread()[current - 1];
            if (spread.length === 1) return this.pages[spread[0]];
            return direction === FlipDirection.FORWARD ? this.pages[spread[0]] : this.pages[spread[1]];
        }
    }
    getBottomPage(direction) {
        const current = this.currentSpreadIndex;
        if (this.render.getOrientation() === Orientation.PORTRAIT) {
            return direction === FlipDirection.FORWARD ? this.pages[current + 1] : this.pages[current - 1];
        } else {
            const spread = direction === FlipDirection.FORWARD ? this.getSpread()[current + 1] : this.getSpread()[current - 1];
            if (spread.length === 1) return this.pages[spread[0]];
            return direction === FlipDirection.FORWARD ? this.pages[spread[1]] : this.pages[spread[0]];
        }
    }
    showNext() {
        if (this.currentSpreadIndex < this.getSpread().length) {
            this.currentSpreadIndex++;
            this.showSpread();
        }
    }
    showPrev() {
        if (this.currentSpreadIndex > 0) {
            this.currentSpreadIndex--;
            this.showSpread();
        }
    }
    getCurrentPageIndex() {
        return this.currentPageIndex;
    }
    show(pageNum = null) {
        if (pageNum === null) pageNum = this.currentPageIndex;
        if (pageNum < 0 || pageNum >= this.pages.length) return;
        const spreadIndex = this.getSpreadIndexByPage(pageNum);
        if (spreadIndex !== null) {
            this.currentSpreadIndex = spreadIndex;
            this.showSpread();
        }
    }
    getCurrentSpreadIndex() {
        return this.currentSpreadIndex;
    }
    setCurrentSpreadIndex(newIndex) {
        if (newIndex >= 0 && newIndex < this.getSpread().length) {
            this.currentSpreadIndex = newIndex;
        } else {
            throw new Error('Invalid page');
        }
    }
    showSpread() {
        const spread = this.getSpread()[this.currentSpreadIndex];
        if (spread.length === 2) {
            this.render.setLeftPage(this.pages[spread[0]]);
            this.render.setRightPage(this.pages[spread[1]]);
        } else {
            if (this.render.getOrientation() === Orientation.LANDSCAPE) {
                if (spread[0] === this.pages.length - 1) {
                    this.render.setLeftPage(this.pages[spread[0]]);
                    this.render.setRightPage(null);
                } else {
                    this.render.setLeftPage(null);
                    this.render.setRightPage(this.pages[spread[0]]);
                }
            } else {
                this.render.setLeftPage(null);
                this.render.setRightPage(this.pages[spread[0]]);
            }
        }
        this.currentPageIndex = spread[0];
        this.app.updatePageIndex(this.currentPageIndex);
    }
}

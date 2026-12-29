import app from 'flarum/admin/app';
import ExtensionPage, { type ExtensionPageAttrs } from 'flarum/admin/components/ExtensionPage';
import type { SaveSubmitEvent } from 'flarum/admin/components/AdminPage';
import SettingsSection from 'flarum/admin/components/SettingsSection';
import Button from 'flarum/common/components/Button';
import Switch from 'flarum/common/components/Switch';
import Select from 'flarum/common/components/Select';
import Form from 'flarum/common/components/Form';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import type { TabItem } from 'flarum/common/components/Tabs';
import extractText from 'flarum/common/utils/extractText';
import type ItemList from 'flarum/common/utils/ItemList';
import GenerateModal from './GenerateModal';
import type { GenerateStep } from './GenerateModal';
import CreateTemplateModal from './CreateTemplateModal';
import type { CustomTemplate } from './CreateTemplateModal';
import type Mithril from 'mithril';
import getActiveYear from '../utils/activeYear';

function formatBytes(bytes: number): string {
  if (!bytes || bytes === 0) return '0 B';
  if (bytes < 1024) return bytes + ' B';
  if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(1) + ' KB';
  return (bytes / (1024 * 1024)).toFixed(1) + ' MB';
}

type SlideSection = {
  key: string;
  icon: string;
  label: string;
  slides: string[];
};

type CustomTemplateVariable = {
  variable: string;
  description: string | null;
  scope?: 'user' | 'community';
};

type CustomVariableGroup = {
  key: string;
  title: string | null;
  icon: string;
  variables: CustomTemplateVariable[];
};

type VariableRow = {
  variable: string;
  description: string;
};

type VariableGroupCard = {
  key: string;
  title: Mithril.Children;
  icon: string;
  variables: VariableRow[];
};

const USER_SLIDE_SECTIONS: SlideSection[] = [
  {
    key: 'core',
    icon: 'fas fa-cube',
    label: 'huseyinfiliz-rewind.admin.settings.section_core',
    slides: ['post_count', 'discussion_count', 'active_days', 'word_count', 'most_active_month', 'top_words', 'night_owl'],
  },
  {
    key: 'content',
    icon: 'fas fa-trophy',
    label: 'huseyinfiliz-rewind.admin.settings.section_content',
    slides: ['best_post', 'top_emojis'],
  },
  {
    key: 'social',
    icon: 'fas fa-heart',
    label: 'huseyinfiliz-rewind.admin.settings.section_social',
    slides: ['top_tag', 'likes_given', 'likes_received', 'best_friend', 'best_friend_mentions', 'badges_earned', 'best_answers'],
  },
];

const COMMUNITY_SLIDE_SECTIONS: SlideSection[] = [
  {
    key: 'community_overview',
    icon: 'fas fa-cube',
    label: 'huseyinfiliz-rewind.admin.settings.section_core',
    slides: ['year-overview', 'busiest_month', 'peak_hour', 'total_words', 'new_members'],
  },
  {
    key: 'community_people',
    icon: 'fas fa-users',
    label: 'huseyinfiliz-rewind.admin.settings.section_people',
    slides: ['top_contributors', 'most_loved', 'most_active_user'],
  },
  {
    key: 'community_content',
    icon: 'fas fa-trophy',
    label: 'huseyinfiliz-rewind.admin.settings.section_content',
    slides: ['star_post', 'top_discussion', 'top_tag'],
  },
  {
    key: 'community_achievements',
    icon: 'fas fa-medal',
    label: 'huseyinfiliz-rewind.admin.settings.section_achievements',
    slides: ['best_answers_leaderboard', 'badge_leaderboard'],
  },
];

export default class RewindSettingsPage extends ExtensionPage {
  private slidesSubTab: string = 'user';
  private expandedSections: Set<string> = new Set(['core', 'community_overview']);
  private historicalYears: number[] = [];

  private customTemplates: CustomTemplate[] = [];
  private customVariables: CustomVariableGroup[] = [];
  private loadingTemplates: boolean = false;
  private templatesLoaded: boolean = false;
  activeYear(): number {
    return Number(this.setting('huseyinfiliz-rewind.automatic_year')())
      ? app.forum.attribute<number>('rewindPreviousYear')
      : Number(this.setting('huseyinfiliz-rewind.active_year')()) || app.forum.attribute<number>('rewindPreviousYear');
  }

  private editingTemplate: CustomTemplate | null = null;
  private editorContent: string = '';
  private originalContent: string = '';
  private savingTemplate: boolean = false;
  private showVariablesInEditor: boolean = false;

  oninit(vnode: Mithril.Vnode<any, any>) {
    super.oninit(vnode);
    this.loadHistoricalYears();
    this.loadTemplates();
  }

  async loadHistoricalYears() {
    try {
      const response = await app.request<{ years: Array<{ year: number }> }>({
        method: 'POST',
        url: app.forum.attribute('apiUrl') + '/rw-snaps/year-stats',
      });
      if (response && response.years) {
        this.historicalYears = response.years.map((y) => Number(y.year)).filter((y) => !isNaN(y) && y >= 2000 && y <= 2100);
        m.redraw();
      }
    } catch {
      // Gracefully fall back to local years
    }
  }

  async loadTemplates() {
    this.loadingTemplates = true;
    m.redraw();
    try {
      const response = await app.request<{ templates: CustomTemplate[]; customVariables?: CustomVariableGroup[]; activeYear: number }>({
        method: 'GET',
        url: app.forum.attribute('apiUrl') + '/rewind-templates',
      });
      if (response && response.templates) {
        this.customTemplates = response.templates;
        this.customVariables = response.customVariables || [];
        this.templatesLoaded = true;
      }
    } catch (e) {
      console.error('Failed to load custom templates', e);
    } finally {
      this.loadingTemplates = false;
      m.redraw();
    }
  }

  openCreateTemplateModal() {
    const activeYear = this.activeYear();

    app.modal.show(CreateTemplateModal, {
      existingIds: this.customTemplates.map((t) => t.id),
      activeYear: activeYear,
      onCreated: (newTemplate: CustomTemplate) => {
        this.customTemplates.unshift(newTemplate);
        this.editTemplate(newTemplate);
      },
    });
  }

  async editTemplate(template: CustomTemplate) {
    this.editingTemplate = template;
    this.editorContent = template.content ?? '';
    this.originalContent = template.content ?? '';
    m.redraw();

    if (template.content === undefined) {
      try {
        const response = await app.request<{ template: CustomTemplate }>({
          method: 'GET',
          url: `${app.forum.attribute('apiUrl')}/rewind-templates/${template.id}`,
        });
        if (response && response.template) {
          this.editingTemplate = response.template;
          this.editorContent = response.template.content || '';
          this.originalContent = response.template.content || '';
          m.redraw();
        }
      } catch (e) {
        app.alerts.show({ type: 'error' }, app.translator.trans('huseyinfiliz-rewind.admin.templates.load_error'));
      }
    }
  }

  async saveTemplate() {
    if (!this.editingTemplate || this.savingTemplate) return;
    this.savingTemplate = true;
    m.redraw();

    try {
      const response = await app.request<{ template: CustomTemplate }>({
        method: 'PUT',
        url: `${app.forum.attribute('apiUrl')}/rewind-templates/${this.editingTemplate.id}`,
        body: { content: this.editorContent },
      });

      if (response && response.template) {
        this.editingTemplate = response.template;
        this.originalContent = this.editorContent;
        const idx = this.customTemplates.findIndex((t) => t.id === response.template.id);
        if (idx !== -1) {
          this.customTemplates[idx] = response.template;
        }
        app.alerts.show({ type: 'success' }, app.translator.trans('huseyinfiliz-rewind.admin.templates.saved_success'));
      }
    } catch (e: any) {
      app.alerts.show({ type: 'error' }, e?.response?.error || app.translator.trans('huseyinfiliz-rewind.admin.templates.save_error'));
    } finally {
      this.savingTemplate = false;
      m.redraw();
    }
  }

  async deleteTemplate(template: CustomTemplate) {
    const rawMessage = app.translator.trans('huseyinfiliz-rewind.admin.templates.delete_confirm', {
      filename: template.filename,
    });
    let confirmMessage = extractText(rawMessage);
    if (!confirmMessage || confirmMessage.includes('{filename}')) {
      confirmMessage = `Are you sure you want to delete ${template.filename}? Rewind will automatically fall back to the built-in default template.`;
    }

    if (
      !(await app.confirm({
        message: confirmMessage,
        confirmText: app.translator.trans('huseyinfiliz-rewind.admin.templates.delete'),
        danger: true,
      }))
    ) {
      return;
    }

    app
      .request({
        method: 'DELETE',
        url: `${app.forum.attribute('apiUrl')}/rewind-templates/${template.id}`,
      })
      .then(() => {
        this.customTemplates = this.customTemplates.filter((t) => t.id !== template.id);
        if (this.editingTemplate?.id === template.id) {
          this.editingTemplate = null;
          this.editorContent = '';
          this.originalContent = '';
        }
        app.alerts.show({ type: 'success' }, app.translator.trans('huseyinfiliz-rewind.admin.templates.deleted_success'));
        m.redraw();
      })
      .catch((e: any) => {
        app.alerts.show({ type: 'error' }, e?.response?.error || app.translator.trans('huseyinfiliz-rewind.admin.templates.delete_error'));
      });
  }

  async exitEditor() {
    const isDirty = this.editorContent !== this.originalContent;
    if (
      isDirty &&
      !(await app.confirm({
        message: app.translator.trans('huseyinfiliz-rewind.admin.templates.unsaved_exit_confirm'),
        danger: true,
      }))
    ) {
      return;
    }
    this.editingTemplate = null;
    this.editorContent = '';
    this.originalContent = '';
    m.redraw();
  }

  handleEditorKeydown(e: KeyboardEvent) {
    const textarea = e.target as HTMLTextAreaElement;

    // Ctrl+S or Cmd+S shortcut to save
    if ((e.ctrlKey || e.metaKey) && e.key === 's') {
      e.preventDefault();
      this.saveTemplate();
      return;
    }

    // Tab key: insert 4 spaces
    if (e.key === 'Tab') {
      e.preventDefault();
      const start = textarea.selectionStart;
      const end = textarea.selectionEnd;
      const value = textarea.value;

      textarea.value = value.substring(0, start) + '    ' + value.substring(end);
      textarea.selectionStart = textarea.selectionEnd = start + 4;
      this.editorContent = textarea.value;
      m.redraw();
    }
  }

  getTemplateIcon(type: string): string {
    if (type === 'community') return 'fas fa-users';
    if (type === 'error') return 'fas fa-exclamation-triangle';
    return 'fas fa-user';
  }

  saveSettings(e: SaveSubmitEvent) {
    const yearRaw = this.setting('huseyinfiliz-rewind.active_year')();
    const yearVal = Number(yearRaw);
    if (!yearVal || !Number.isInteger(yearVal) || yearVal < 2000 || yearVal > 2100) {
      app.alerts.show({ type: 'error' }, app.translator.trans('huseyinfiliz-rewind.admin.settings.invalid_active_year'));
      return Promise.reject();
    }
    return super.saveSettings(e);
  }

  pageTabItems(): ItemList<TabItem> {
    const items = super.pageTabItems();
    const unsavedTabs = this.unsavedTabs();
    const unsavedLabel = extractText(app.translator.trans('core.admin.extension.unsaved_changes'));

    items.add(
      'general',
      {
        id: 'general',
        label: app.translator.trans('huseyinfiliz-rewind.admin.tabs.general'),
        icon: 'fas fa-cog',
        indicator: unsavedTabs.has('general'),
        indicatorLabel: unsavedTabs.has('general') ? unsavedLabel : undefined,
      },
      100
    );
    items.add(
      'slides',
      {
        id: 'slides',
        label: app.translator.trans('huseyinfiliz-rewind.admin.tabs.slides'),
        icon: 'fas fa-layer-group',
        indicator: unsavedTabs.has('slides'),
        indicatorLabel: unsavedTabs.has('slides') ? unsavedLabel : undefined,
      },
      90
    );
    items.add(
      'templates',
      {
        id: 'templates',
        label: app.translator.trans('huseyinfiliz-rewind.admin.tabs.templates'),
        icon: 'fas fa-code',
        indicator: unsavedTabs.has('templates'),
        indicatorLabel: unsavedTabs.has('templates') ? unsavedLabel : undefined,
      },
      80
    );
    items.add(
      'advanced',
      {
        id: 'advanced',
        label: app.translator.trans('huseyinfiliz-rewind.admin.tabs.advanced'),
        icon: 'fas fa-wrench',
      },
      70
    );

    return items;
  }

  pageTabContent(tab: string, vnode: Mithril.VnodeDOM<ExtensionPageAttrs, this>): Mithril.Children {
    let content: Mithril.Children;

    switch (tab) {
      case 'general':
        content = this.generalTab();
        break;
      case 'slides':
        content = this.slidesTab();
        break;
      case 'templates':
        content = this.templatesTab();
        break;
      case 'advanced':
        content = this.advancedTab();
        break;
      default:
        return super.pageTabContent(tab, vnode);
    }

    return <div className="ExtensionPage-settings RewindSettings">{content}</div>;
  }

  generalTab(): Mithril.Children {
    return (
      <Form className="AdminPage-settingsForm AdminPage-settingsForm--sectioned">
        <SettingsSection
          id="huseyinfiliz-rewind-section-availability"
          label={app.translator.trans('huseyinfiliz-rewind.admin.settings.general_availability_section_title')}
          description={app.translator.trans('huseyinfiliz-rewind.admin.settings.general_availability_section_description')}
          icon="fas fa-calendar-check"
        >
          <div className="Form-group">
            {this.buildSettingComponent({
              type: 'boolean',
              setting: 'huseyinfiliz-rewind.enabled',
              label: app.translator.trans('huseyinfiliz-rewind.admin.settings.enabled_label'),
            })}
          </div>
          <div className="Form-group">
            {this.buildSettingComponent({
              type: 'boolean',
              setting: 'huseyinfiliz-rewind.automatic_year',
              label: app.translator.trans('huseyinfiliz-rewind.admin.settings.automatic_year_label'),
            })}
            <p className="helpText">
              {app.translator.trans('huseyinfiliz-rewind.admin.settings.automatic_year_help', { year: app.forum.attribute('rewindPreviousYear') })}
            </p>
          </div>
          <div className="Form-group">
            <label>{app.translator.trans('huseyinfiliz-rewind.admin.settings.active_year_label')}</label>
            <input
              className="FormControl"
              type="number"
              min="2000"
              max="2100"
              step="1"
              bidi={this.setting('huseyinfiliz-rewind.active_year')}
              disabled={!!Number(this.setting('huseyinfiliz-rewind.automatic_year')())}
            />
          </div>
          <div className="Form-group">
            {this.buildSettingComponent({
              type: 'boolean',
              setting: 'huseyinfiliz-rewind.automatic_community',
              label: app.translator.trans('huseyinfiliz-rewind.admin.settings.automatic_community_label'),
            })}
            <p className="helpText">{app.translator.trans('huseyinfiliz-rewind.admin.settings.automatic_community_help')}</p>
          </div>
        </SettingsSection>
        <SettingsSection
          id="huseyinfiliz-rewind-section-privacy"
          label={app.translator.trans('huseyinfiliz-rewind.admin.settings.general_privacy_section_title')}
          description={app.translator.trans('huseyinfiliz-rewind.admin.settings.general_privacy_section_description')}
          icon="fas fa-shield-alt"
        >
          <div className="Form-group">
            {this.buildSettingComponent({
              type: 'boolean',
              setting: 'huseyinfiliz-rewind.public_content_only',
              label: app.translator.trans('huseyinfiliz-rewind.admin.settings.public_content_only_label'),
            })}
            <p className="helpText">{app.translator.trans('huseyinfiliz-rewind.admin.settings.public_content_only_help')}</p>
          </div>
          <div className="Form-group">
            {this.buildSettingComponent({
              type: 'boolean',
              setting: 'huseyinfiliz-rewind.default_public',
              label: app.translator.trans('huseyinfiliz-rewind.admin.settings.default_public_label'),
            })}
            <p className="helpText">{app.translator.trans('huseyinfiliz-rewind.admin.settings.default_public_help')}</p>
          </div>
          <div className="Form-group">
            {this.buildSettingComponent({
              type: 'boolean',
              setting: 'huseyinfiliz-rewind.show_menu_link',
              label: app.translator.trans('huseyinfiliz-rewind.admin.settings.show_menu_link_label'),
            })}
          </div>
          <div className="Form-group">
            {this.buildSettingComponent({
              type: 'boolean',
              setting: 'huseyinfiliz-rewind.community_comparison_enabled',
              label: app.translator.trans('huseyinfiliz-rewind.admin.settings.community_comparison_label'),
            })}
            <p className="helpText">{app.translator.trans('huseyinfiliz-rewind.admin.settings.community_comparison_help')}</p>
          </div>
        </SettingsSection>
        <div className="Form-group Form-controls">
          {this.submitButton()}
          {this.resetRewindSettingsButton()}
        </div>
      </Form>
    );
  }

  resetRewindSettingsButton(): Mithril.Children {
    const items = [
      { key: 'huseyinfiliz-rewind.enabled', label: app.translator.trans('huseyinfiliz-rewind.admin.settings.enabled_label') },
      { key: 'huseyinfiliz-rewind.automatic_year', label: app.translator.trans('huseyinfiliz-rewind.admin.settings.automatic_year_label') },
      { key: 'huseyinfiliz-rewind.active_year', label: app.translator.trans('huseyinfiliz-rewind.admin.settings.active_year_label') },
      { key: 'huseyinfiliz-rewind.automatic_community', label: app.translator.trans('huseyinfiliz-rewind.admin.settings.automatic_community_label') },
      { key: 'huseyinfiliz-rewind.public_content_only', label: app.translator.trans('huseyinfiliz-rewind.admin.settings.public_content_only_label') },
      { key: 'huseyinfiliz-rewind.default_public', label: app.translator.trans('huseyinfiliz-rewind.admin.settings.default_public_label') },
      { key: 'huseyinfiliz-rewind.show_menu_link', label: app.translator.trans('huseyinfiliz-rewind.admin.settings.show_menu_link_label') },
      {
        key: 'huseyinfiliz-rewind.community_comparison_enabled',
        label: app.translator.trans('huseyinfiliz-rewind.admin.settings.community_comparison_label'),
      },
      { key: 'huseyinfiliz-rewind.hidden_user_slides', label: app.translator.trans('huseyinfiliz-rewind.admin.settings.slides_user') },
      { key: 'huseyinfiliz-rewind.hidden_community_slides', label: app.translator.trans('huseyinfiliz-rewind.admin.settings.slides_community') },
      {
        key: 'huseyinfiliz-rewind.year_render_modes',
        label: app.translator.trans('huseyinfiliz-rewind.admin.settings.year_presentation_modes_title'),
      },
    ];
    const title = extractText(
      app.translator.trans('core.admin.extension.reset_settings.title_extension', {
        extensionTitle: this.extension.extra['flarum-extension'].title,
      })
    );

    return this.resetButton(items, title, this.extension.id);
  }

  slidesTab(): Mithril.Children {
    return (
      <Form className="AdminPage-settingsForm AdminPage-settingsForm--sectioned">
        <SettingsSection
          id="huseyinfiliz-rewind-section-slides"
          label={app.translator.trans('huseyinfiliz-rewind.admin.settings.slides_section_title')}
          description={app.translator.trans('huseyinfiliz-rewind.admin.settings.slides_help')}
          icon="fas fa-layer-group"
        >
          <div className="RewindSettings-metricsPills">
            <button
              className={'RewindSettings-pill' + (this.slidesSubTab === 'user' ? ' active' : '')}
              onclick={() => {
                this.slidesSubTab = 'user';
              }}
              type="button"
            >
              <i className="fas fa-user" /> {app.translator.trans('huseyinfiliz-rewind.admin.settings.slides_user')}
            </button>
            <button
              className={'RewindSettings-pill' + (this.slidesSubTab === 'community' ? ' active' : '')}
              onclick={() => {
                this.slidesSubTab = 'community';
              }}
              type="button"
            >
              <i className="fas fa-users" /> {app.translator.trans('huseyinfiliz-rewind.admin.settings.slides_community')}
            </button>
          </div>
          {this.slidesSubTab === 'user' && this.renderSlideToggles(USER_SLIDE_SECTIONS, 'huseyinfiliz-rewind.hidden_user_slides', 'slide')}
          {this.slidesSubTab === 'community' &&
            this.renderSlideToggles(COMMUNITY_SLIDE_SECTIONS, 'huseyinfiliz-rewind.hidden_community_slides', 'community_slide')}
        </SettingsSection>
        <div className="Form-group Form-controls">
          {this.submitButton()}
          {this.resetRewindSettingsButton()}
        </div>
      </Form>
    );
  }

  renderSlideToggles(sections: SlideSection[], settingKey: string, labelPrefix: string): Mithril.Children {
    const rawVal = this.setting(settingKey)();
    let hiddenSlides: string[] = [];
    try {
      hiddenSlides = JSON.parse(rawVal || '[]');
    } catch {
      hiddenSlides = [];
    }

    const toggle = (slide: string, visible: boolean) => {
      let current = [...hiddenSlides];
      if (visible) {
        current = current.filter((s) => s !== slide);
      } else {
        if (!current.includes(slide)) current.push(slide);
      }
      this.setting(settingKey)(JSON.stringify(current));
    };

    return (
      <div>
        {sections.map((section) => {
          const isExpanded = this.expandedSections.has(section.key);
          return (
            <div className={'RewindSettings-accordion' + (isExpanded ? ' RewindSettings-accordion--open' : '')} key={section.key}>
              <button className="RewindSettings-accordionHeader" type="button" onclick={() => this.toggleSection(section.key)}>
                <i className={section.icon + ' RewindSettings-accordionIcon'} />
                <span className="RewindSettings-accordionTitle">{app.translator.trans(section.label)}</span>
                <i className={'fas ' + (isExpanded ? 'fa-chevron-up' : 'fa-chevron-down') + ' RewindSettings-accordionChevron'} />
              </button>
              {isExpanded && (
                <div className="RewindSettings-accordionBody">
                  <div className="RewindSettings-metricsGrid">
                    {section.slides.map((slide) => (
                      <Switch key={slide} state={!hiddenSlides.includes(slide)} onchange={(val: boolean) => toggle(slide, val)}>
                        {app.translator.trans(`huseyinfiliz-rewind.admin.settings.${labelPrefix}_${slide}`)}
                      </Switch>
                    ))}
                  </div>
                </div>
              )}
            </div>
          );
        })}
      </div>
    );
  }

  toggleSection(key: string) {
    if (this.expandedSections.has(key)) {
      this.expandedSections.delete(key);
    } else {
      this.expandedSections.add(key);
    }
  }

  advancedTab(): Mithril.Children {
    return (
      <div className="RewindSettings-sections">
        <SettingsSection
          id="huseyinfiliz-rewind-section-generate-community"
          label={app.translator.trans('huseyinfiliz-rewind.admin.settings.generate_community_title')}
          description={app.translator.trans('huseyinfiliz-rewind.admin.settings.generate_community_help')}
          icon="fas fa-magic"
        >
          <div className="Form-group">
            <Button className="Button Button--primary" icon="fas fa-magic" onclick={() => this.openCommunityGenerateModal()}>
              {app.translator.trans('huseyinfiliz-rewind.admin.settings.generate_community_button')}
            </Button>
          </div>
        </SettingsSection>
        <SettingsSection
          id="huseyinfiliz-rewind-section-generate-users"
          label={app.translator.trans('huseyinfiliz-rewind.admin.settings.advanced_users_section_title')}
          description={app.translator.trans('huseyinfiliz-rewind.admin.settings.advanced_users_section_description')}
          icon="fas fa-users"
        >
          <div className="Form-group">
            <h4>{app.translator.trans('huseyinfiliz-rewind.admin.settings.generate_users_title')}</h4>
            <p className="helpText">{app.translator.trans('huseyinfiliz-rewind.admin.settings.generate_users_help')}</p>
            <Button className="Button Button--primary" icon="fas fa-users" onclick={() => this.openUserBatchGenerateModal()}>
              {app.translator.trans('huseyinfiliz-rewind.admin.settings.generate_users_button')}
            </Button>
          </div>
          <div className="Form-group">
            <h4>{app.translator.trans('huseyinfiliz-rewind.admin.settings.regenerate_users_title')}</h4>
            <p className="helpText">{app.translator.trans('huseyinfiliz-rewind.admin.settings.regenerate_users_help')}</p>
            <Button className="Button" icon="fas fa-sync" onclick={() => this.openUserBatchGenerateModal(true)}>
              {app.translator.trans('huseyinfiliz-rewind.admin.settings.regenerate_users_button')}
            </Button>
          </div>
        </SettingsSection>
        <SettingsSection
          id="huseyinfiliz-rewind-section-delete-users"
          label={app.translator.trans('huseyinfiliz-rewind.admin.settings.delete_rewinds_title')}
          description={app.translator.trans('huseyinfiliz-rewind.admin.settings.delete_rewinds_help')}
          icon="fas fa-trash"
        >
          <div className="Form-group">
            <Button className="Button Button--danger" icon="fas fa-trash" onclick={() => this.openDeleteRewindsModal()}>
              {app.translator.trans('huseyinfiliz-rewind.admin.settings.delete_rewinds_button')}
            </Button>
          </div>
        </SettingsSection>
      </div>
    );
  }

  async loadGroupOptions(): Promise<Array<{ value: any; label: string }>> {
    const options: Array<{ value: any; label: string }> = [
      { value: '', label: app.translator.trans('huseyinfiliz-rewind.admin.generate_modal.all_users') as string },
    ];
    try {
      const response = await app.request<{ groups: Array<{ id: number; namePlural: string; count: number }> }>({
        method: 'POST',
        url: app.forum.attribute('apiUrl') + '/rw-snaps/groups',
      });
      for (const g of response.groups || []) {
        options.push({ value: String(g.id), label: `${g.namePlural} (${g.count})` });
      }
    } catch (e) {
      console.error('Failed to load group options', e);
    }
    return options;
  }

  async loadYearOptions(): Promise<Array<{ value: any; label: string }>> {
    try {
      const response = await app.request<{ years: Array<{ year: number; count: number }> }>({
        method: 'POST',
        url: app.forum.attribute('apiUrl') + '/rw-snaps/year-stats',
      });
      return (response.years || []).map((y) => ({
        value: String(y.year),
        label: `${y.year} (${y.count} users)`,
      }));
    } catch (e) {
      console.error('Failed to load year options', e);
      return [];
    }
  }

  openCommunityGenerateModal() {
    const activeYear = getActiveYear();

    app.modal.show(GenerateModal, {
      title: app.translator.trans('huseyinfiliz-rewind.admin.generate_modal.community_title') as string,
      configFields: [
        {
          type: 'number' as const,
          key: 'year',
          label: app.translator.trans('huseyinfiliz-rewind.admin.generate_modal.year_label') as string,
          value: activeYear,
        },
      ],
      loadSteps: async (config: Record<string, any>): Promise<GenerateStep[]> => {
        const response = await app.request<{ steps: string[] }>({
          method: 'POST',
          url: app.forum.attribute('apiUrl') + '/rw-community/generate-steps',
          body: { year: config.year },
        });
        return (response.steps || []).map((key) => ({ key, label: key.replace(/_/g, ' ') }));
      },
      executeStep: async (step: GenerateStep, config: Record<string, any>) => {
        let complete = false;
        while (!complete) {
          const result = await app.request<{ data: { stepComplete: boolean } }>({
            method: 'POST',
            url: app.forum.attribute('apiUrl') + '/rw-community/generate-step',
            body: { step: step.key, year: config.year },
          });
          complete = result.data.stepComplete;
        }
      },
    });
  }

  openUserBatchGenerateModal(regenerate = false) {
    const activeYear = getActiveYear();

    app.modal.show(GenerateModal, {
      title: app.translator.trans(
        regenerate ? 'huseyinfiliz-rewind.admin.settings.regenerate_users_title' : 'huseyinfiliz-rewind.admin.generate_modal.users_title'
      ) as string,
      configFields: [
        {
          type: 'number' as const,
          key: 'year',
          label: app.translator.trans('huseyinfiliz-rewind.admin.generate_modal.year_label') as string,
          value: activeYear,
        },
        {
          type: 'select' as const,
          key: 'group',
          label: app.translator.trans('huseyinfiliz-rewind.admin.generate_modal.group_label') as string,
          value: '',
          loadOptions: () => this.loadGroupOptions(),
        },
      ],
      loadSteps: async (config: Record<string, any>): Promise<GenerateStep[]> => {
        const body: Record<string, any> = { year: config.year, regenerate };
        if (config.group) body.group = parseInt(config.group, 10);
        const response = await app.request<{ users: Array<{ id: number; username: string }> }>({
          method: 'POST',
          url: app.forum.attribute('apiUrl') + '/rw-snaps/missing-users',
          body,
        });
        return (response.users || []).map((u) => ({ key: String(u.id), label: u.username }));
      },
      executeStep: async (step: GenerateStep, config: Record<string, any>) => {
        await app.request({
          method: 'POST',
          url: app.forum.attribute('apiUrl') + '/rw-snaps/generate-for-user',
          body: { userId: parseInt(step.key, 10), year: config.year },
        });
      },
    });
  }

  openDeleteRewindsModal() {
    app.modal.show(GenerateModal, {
      title: app.translator.trans('huseyinfiliz-rewind.admin.generate_modal.delete_title') as string,
      confirmMode: true,
      confirmLabel: app.translator.trans('huseyinfiliz-rewind.admin.generate_modal.delete_confirm') as string,
      configFields: [
        {
          type: 'select' as const,
          key: 'year',
          label: app.translator.trans('huseyinfiliz-rewind.admin.generate_modal.year_label') as string,
          value: '',
          loadOptions: () => this.loadYearOptions(),
        },
        {
          type: 'select' as const,
          key: 'group',
          label: app.translator.trans('huseyinfiliz-rewind.admin.generate_modal.group_label') as string,
          value: '',
          loadOptions: () => this.loadGroupOptions(),
        },
      ],
      loadSteps: async () => [],
      executeStep: async () => {},
      onConfirm: async (config: Record<string, any>) => {
        const response = await app.request<{ deleted: number }>({
          method: 'POST',
          url: app.forum.attribute('apiUrl') + '/rw-snaps/batch-delete',
          body: { year: parseInt(config.year, 10), group: config.group ? parseInt(config.group, 10) : null },
        });
        return response.deleted;
      },
    });
  }

  templatesTab(): Mithril.Children {
    if (this.editingTemplate) {
      return <div className="RewindSettings-card">{this.templateEditorView()}</div>;
    }
    return this.templateListView();
  }

  templateListView(): Mithril.Children {
    const activeYear = this.activeYear();
    const showVariables = this.expandedSections.has('ref_variables');
    const showExamples = this.expandedSections.has('ref_examples');

    return (
      <Form className="AdminPage-settingsForm AdminPage-settingsForm--sectioned">
        <SettingsSection
          id="huseyinfiliz-rewind-section-templates"
          label={app.translator.trans('huseyinfiliz-rewind.admin.templates.title')}
          description={app.translator.trans('huseyinfiliz-rewind.admin.templates.help')}
          icon="fas fa-file-code"
        >
          <div className="RewindSettings-sectionToolbar">
            <Button type="button" className="Button Button--primary" icon="fas fa-plus" onclick={() => this.openCreateTemplateModal()}>
              {app.translator.trans('huseyinfiliz-rewind.admin.templates.create_button')}
            </Button>
          </div>

          {this.loadingTemplates ? (
            <div className="RewindSettings-loading">
              <LoadingIndicator />
            </div>
          ) : this.customTemplates.length === 0 ? (
            <div className="RewindSettings-emptyState">
              <i className="fas fa-info-circle RewindSettings-emptyStateIcon" />
              <div className="RewindSettings-emptyStateBody">
                <strong>{app.translator.trans('huseyinfiliz-rewind.admin.templates.no_templates_found')}</strong>
                <p className="helpText">{app.translator.trans('huseyinfiliz-rewind.admin.templates.empty_help')}</p>
              </div>
            </div>
          ) : (
            <div className="RewindSettings-list">
              {this.customTemplates.map((template) => (
                <div className="RewindSettings-itemRow RewindSettings-templateRow" key={template.id}>
                  <div className="RewindSettings-templateRowLeft">
                    <i className={this.getTemplateIcon(template.type) + ' RewindSettings-templateRowIcon'} />
                    <div className="RewindSettings-templateRowTitle">
                      <span className="RewindSettings-templateFilename">{template.filename}</span>
                      <span className="RewindSettings-pathBadge">{template.title}</span>
                    </div>
                    <span className="helpText RewindSettings-templateMeta">
                      {formatBytes(template.size)} • {new Date(template.modifiedAt).toLocaleDateString()}
                    </span>
                  </div>
                  <div className="RewindSettings-templateRowActions">
                    <Button type="button" className="Button Button--primary" icon="fas fa-edit" onclick={() => this.editTemplate(template)}>
                      {app.translator.trans('huseyinfiliz-rewind.admin.templates.edit')}
                    </Button>
                    <Button type="button" className="Button Button--danger" icon="fas fa-trash" onclick={() => this.deleteTemplate(template)}>
                      {app.translator.trans('huseyinfiliz-rewind.admin.templates.delete')}
                    </Button>
                  </div>
                </div>
              ))}
            </div>
          )}
        </SettingsSection>

        <SettingsSection
          id="huseyinfiliz-rewind-section-year-modes"
          label={app.translator.trans('huseyinfiliz-rewind.admin.settings.year_presentation_modes_title')}
          description={app.translator.trans('huseyinfiliz-rewind.admin.settings.year_presentation_modes_help')}
          icon="fas fa-calendar-alt"
        >
          <div className="RewindSettings-list">
            {this.getAllDisplayYears().map((year) => {
              const yearModes = this.getYearModes();
              const currentMode = yearModes[String(year)] || '';

              return (
                <div className="RewindSettings-itemRow RewindSettings-yearModeRow" key={String(year)}>
                  <div className="RewindSettings-yearModeYear">
                    <strong>{year}</strong>
                    {activeYear === year && (
                      <span className="RewindSettings-pathBadge">{app.translator.trans('huseyinfiliz-rewind.admin.templates.active_badge')}</span>
                    )}
                  </div>
                  <Select
                    value={currentMode || 'slideshow'}
                    options={{
                      slideshow: app.translator.trans('huseyinfiliz-rewind.admin.settings.render_mode_slideshow') as string,
                      blade: app.translator.trans('huseyinfiliz-rewind.admin.settings.render_mode_blade') as string,
                    }}
                    onchange={(mode: string) => this.setYearMode(year, mode)}
                  />
                </div>
              );
            })}
          </div>
        </SettingsSection>

        <div className="Form-group Form-controls">
          {this.submitButton()}
          {this.resetRewindSettingsButton()}
        </div>

        <SettingsSection
          id="huseyinfiliz-rewind-section-reference"
          label={app.translator.trans('huseyinfiliz-rewind.admin.settings.templates_reference_title')}
          description={app.translator.trans('huseyinfiliz-rewind.admin.settings.templates_reference_help')}
          icon="fas fa-book-open"
        >
          <div className="RewindSettings-referenceAccordions">
            <div className={'RewindSettings-accordion' + (showVariables ? ' RewindSettings-accordion--open' : '')}>
              <button className="RewindSettings-accordionHeader" type="button" onclick={() => this.toggleSection('ref_variables')}>
                <i className="fas fa-code RewindSettings-accordionIcon" />
                <span className="RewindSettings-accordionTitle">
                  {app.translator.trans('huseyinfiliz-rewind.admin.settings.templates_variables_title')}
                </span>
                <i className={'fas ' + (showVariables ? 'fa-chevron-up' : 'fa-chevron-down') + ' RewindSettings-accordionChevron'} />
              </button>
              {showVariables && (
                <div className="RewindSettings-accordionBody">
                  <p className="helpText">{app.translator.trans('huseyinfiliz-rewind.admin.settings.templates_variables_help')}</p>
                  {this.renderVariablesCheatsheet()}
                </div>
              )}
            </div>

            <div className={'RewindSettings-accordion' + (showExamples ? ' RewindSettings-accordion--open' : '')}>
              <button className="RewindSettings-accordionHeader" type="button" onclick={() => this.toggleSection('ref_examples')}>
                <i className="fas fa-terminal RewindSettings-accordionIcon" />
                <span className="RewindSettings-accordionTitle">
                  {app.translator.trans('huseyinfiliz-rewind.admin.settings.templates_examples_title')}
                </span>
                <i className={'fas ' + (showExamples ? 'fa-chevron-up' : 'fa-chevron-down') + ' RewindSettings-accordionChevron'} />
              </button>
              {showExamples && (
                <div className="RewindSettings-accordionBody">
                  <div className="RewindSettings-snippetBox">
                    <div className="RewindSettings-snippetHeader">
                      <span>{app.translator.trans('huseyinfiliz-rewind.admin.templates.example_stat_card')}</span>
                      <button
                        type="button"
                        className="Button Button--link"
                        onclick={() =>
                          this.copyToClipboard(
                            `<div class="stat-card">\n    <h3>{{ $user->display_name }}'s {{ $year }} Stats</h3>\n    <p>You wrote <strong>{{ number_format($metrics['post_count']['count'] ?? 0) }}</strong> posts!</p>\n</div>`
                          )
                        }
                      >
                        <i className="fas fa-copy" /> {app.translator.trans('huseyinfiliz-rewind.admin.templates.copy')}
                      </button>
                    </div>
                    <pre className="RewindSettings-codeBlock">
                      {`<div class="stat-card">
    <h3>{{ $user->display_name }}'s {{ $year }} Stats</h3>
    <p>You wrote <strong>{{ number_format($metrics['post_count']['count'] ?? 0) }}</strong> posts!</p>
</div>`}
                    </pre>
                  </div>

                  <div className="RewindSettings-snippetBox">
                    <div className="RewindSettings-snippetHeader">
                      <span>{app.translator.trans('huseyinfiliz-rewind.admin.templates.example_loop_words')}</span>
                      <button
                        type="button"
                        className="Button Button--link"
                        onclick={() =>
                          this.copyToClipboard(
                            `@foreach($metrics['top_words']['words'] ?? [] as $w)\n    <span class="badge">{{ $w['word'] }} ({{ $w['count'] }})</span>\n@endforeach`
                          )
                        }
                      >
                        <i className="fas fa-copy" /> {app.translator.trans('huseyinfiliz-rewind.admin.templates.copy')}
                      </button>
                    </div>
                    <pre className="RewindSettings-codeBlock">
                      {`@foreach($metrics['top_words']['words'] ?? [] as $w)
    <span class="badge">{{ $w['word'] }} ({{ $w['count'] }})</span>
@endforeach`}
                    </pre>
                  </div>

                  <div className="RewindSettings-snippetBox">
                    <div className="RewindSettings-snippetHeader">
                      <span>{app.translator.trans('huseyinfiliz-rewind.admin.templates.example_conditional_friend')}</span>
                      <button
                        type="button"
                        className="Button Button--link"
                        onclick={() =>
                          this.copyToClipboard(
                            `@if(!empty($metrics['best_friend']['username']))\n    <div class="best-friend">\n        <span>Best Friend: {{ $metrics['best_friend']['display_name'] }}</span>\n        <span>{{ $metrics['best_friend']['interaction_count'] }} interactions</span>\n    </div>\n@endif`
                          )
                        }
                      >
                        <i className="fas fa-copy" /> {app.translator.trans('huseyinfiliz-rewind.admin.templates.copy')}
                      </button>
                    </div>
                    <pre className="RewindSettings-codeBlock">
                      {`@if(!empty($metrics['best_friend']['username']))
    <div class="best-friend">
        <span>Best Friend: {{ $metrics['best_friend']['display_name'] }}</span>
        <span>{{ $metrics['best_friend']['interaction_count'] }} interactions</span>
    </div>
@endif`}
                    </pre>
                  </div>
                </div>
              )}
            </div>
          </div>
        </SettingsSection>
      </Form>
    );
  }

  templateEditorView(): Mithril.Children {
    if (!this.editingTemplate) return null;

    const isDirty = this.editorContent !== this.originalContent;

    return (
      <div>
        <div className="RewindSettings-editorHeader">
          <div className="RewindSettings-editorHeaderLeft">
            <Button type="button" className="Button" icon="fas fa-arrow-left" onclick={() => this.exitEditor()}>
              {app.translator.trans('huseyinfiliz-rewind.admin.templates.back_to_list')}
            </Button>
            <span className="RewindSettings-editorFilename">{this.editingTemplate.filename}</span>
            <span className="RewindSettings-pathBadge">{this.editingTemplate.title}</span>
            <span className="helpText RewindSettings-templateMeta">
              <code>storage/rewind/views/{this.editingTemplate.filename}</code>
            </span>
            {isDirty && (
              <span className="RewindSettings-unsavedBadge">{app.translator.trans('huseyinfiliz-rewind.admin.templates.unsaved_changes')}</span>
            )}
          </div>
          <div className="RewindSettings-editorHeaderRight">
            <Button type="button" className="Button Button--danger" icon="fas fa-trash" onclick={() => this.deleteTemplate(this.editingTemplate!)}>
              {app.translator.trans('huseyinfiliz-rewind.admin.templates.delete')}
            </Button>
            <Button
              type="button"
              className="Button Button--primary"
              icon="fas fa-save"
              loading={this.savingTemplate}
              disabled={this.savingTemplate || !isDirty}
              onclick={() => this.saveTemplate()}
            >
              {app.translator.trans('huseyinfiliz-rewind.admin.templates.save_changes')}
            </Button>
          </div>
        </div>

        <p className="helpText RewindSettings-editorTip">
          <i className="fas fa-keyboard" />
          {app.translator.trans('huseyinfiliz-rewind.admin.templates.editor_tip')}
        </p>

        <div className="Form-group">
          <textarea
            className="FormControl RewindSettings-codeEditor"
            value={this.editorContent}
            oninput={(e: InputEvent) => {
              this.editorContent = (e.target as HTMLTextAreaElement).value;
            }}
            onkeydown={(e: KeyboardEvent) => this.handleEditorKeydown(e)}
            spellcheck={false}
            autocomplete="off"
            autocapitalize="off"
            rows={28}
          />
        </div>

        <div
          className={
            'RewindSettings-accordion RewindSettings-editorVariables' + (this.showVariablesInEditor ? ' RewindSettings-accordion--open' : '')
          }
        >
          <button
            className="RewindSettings-accordionHeader"
            type="button"
            onclick={() => {
              this.showVariablesInEditor = !this.showVariablesInEditor;
            }}
          >
            <i className="fas fa-code RewindSettings-accordionIcon" />
            <span className="RewindSettings-accordionTitle">{app.translator.trans('huseyinfiliz-rewind.admin.templates.view_variables')}</span>
            <i className={'fas ' + (this.showVariablesInEditor ? 'fa-chevron-up' : 'fa-chevron-down') + ' RewindSettings-accordionChevron'} />
          </button>
          {this.showVariablesInEditor && (
            <div className="RewindSettings-accordionBody">
              <p className="helpText">{app.translator.trans('huseyinfiliz-rewind.admin.settings.templates_variables_help')}</p>
              {this.renderVariablesCheatsheet()}
            </div>
          )}
        </div>
      </div>
    );
  }

  resolveVariableDescription(item: CustomTemplateVariable): string {
    if (item.description !== null && item.description !== '') {
      return item.description;
    }

    const key =
      item.scope === 'community'
        ? 'huseyinfiliz-rewind.admin.templates.custom_community_metric'
        : 'huseyinfiliz-rewind.admin.templates.custom_user_metric';

    return extractText(app.translator.trans(key));
  }

  renderVariablesCheatsheet(): Mithril.Children {
    const extraFor = (groupKey: string): VariableRow[] =>
      (this.customVariables.find((g) => g.key === groupKey)?.variables || []).map((item) => ({
        variable: item.variable,
        description: this.resolveVariableDescription(item),
      }));

    const builtInCards: VariableGroupCard[] = [
      {
        key: 'context',
        title: app.translator.trans('huseyinfiliz-rewind.admin.templates.var_group_context'),
        icon: 'fas fa-user',
        variables: [
          { variable: '$user->username', description: 'Username handle' },
          { variable: '$user->display_name', description: 'Display name' },
          { variable: '$user->avatar_url', description: 'Avatar image URL' },
          { variable: '$user->id', description: 'User ID number' },
          { variable: '$year', description: 'Active rewind year' },
          { variable: '$forumTitle', description: 'Forum title string' },
          { variable: '$isOwner', description: 'True if viewer is owner' },
          { variable: '$canModerate', description: 'True if viewer is admin/moderator' },
          ...extraFor('context'),
        ],
      },
      {
        key: 'user_activity',
        title: app.translator.trans('huseyinfiliz-rewind.admin.templates.var_group_user_activity'),
        icon: 'fas fa-chart-bar',
        variables: [
          { variable: "$metrics['post_count']['count']", description: 'Total posts created' },
          { variable: "$metrics['discussion_count']['count']", description: 'Total discussions started' },
          { variable: "$metrics['active_days']['count']", description: 'Total active days in year' },
          { variable: "$metrics['word_count']['count']", description: 'Total words written' },
          { variable: "$metrics['most_active_month']['peak_month']", description: 'Peak active month (1-12)' },
          { variable: "$metrics['most_active_month']['peak_count']", description: 'Posts in peak month' },
          { variable: "$metrics['night_owl']['peak_hour']", description: 'Most active hour (0-23)' },
          { variable: "$metrics['night_owl']['is_night_owl']", description: 'True if active at night' },
          ...extraFor('user_activity'),
        ],
      },
      {
        key: 'social_content',
        title: app.translator.trans('huseyinfiliz-rewind.admin.templates.var_group_social_content'),
        icon: 'fas fa-heart',
        variables: [
          { variable: "$metrics['best_post']['content_html']", description: 'HTML content of top post' },
          { variable: "$metrics['best_post']['discussion_title']", description: 'Title of thread' },
          { variable: "$metrics['best_post']['count']", description: 'Likes/reactions count' },
          { variable: "$metrics['top_tag']['tag_name']", description: 'Top tag name' },
          { variable: "$metrics['top_tag']['tag_color']", description: 'Tag color code' },
          { variable: "$metrics['best_friend']['display_name']", description: 'Top collaborator name' },
          { variable: "$metrics['best_friend']['avatar_url']", description: 'Collaborator avatar URL' },
          { variable: "$metrics['likes_received']['count']", description: 'Total likes received' },
          { variable: "$metrics['likes_given']['count']", description: 'Total likes given' },
          { variable: "$metrics['best_answers']['count']", description: 'Best answers solved' },
          { variable: "$metrics['badges_earned']['count']", description: 'Badges earned' },
          ...extraFor('social_content'),
        ],
      },
      {
        key: 'community',
        title: app.translator.trans('huseyinfiliz-rewind.admin.templates.var_group_community'),
        icon: 'fas fa-users',
        variables: [
          { variable: "$metrics['new_users']['count']", description: 'New members registered' },
          { variable: "$metrics['total_posts']['count']", description: 'Forum-wide total posts' },
          { variable: "$metrics['total_discussions']['count']", description: 'Forum-wide discussions' },
          { variable: "$metrics['total_words']['total_words']", description: 'Total words across forum' },
          { variable: "$metrics['total_words']['avg_words_per_post']", description: 'Average words per post' },
          { variable: "$metrics['busiest_month']['peak_month']", description: 'Community busiest month (1-12)' },
          { variable: "$metrics['busiest_month']['peak_count']", description: 'Posts in busiest month' },
          { variable: "$metrics['peak_hour']['peak_hour']", description: 'Community peak hour (0-23)' },
          { variable: "$metrics['peak_hour']['peak_count']", description: 'Posts in peak hour' },
          { variable: "$metrics['top_tag']['name']", description: 'Most used tag name' },
          { variable: "$metrics['top_tag']['discussion_count']", description: 'Discussions in top tag' },
          { variable: "$metrics['top_discussion']['title']", description: 'Most active discussion' },
          { variable: "$metrics['most_active_user']['username']", description: 'Top member username' },
          { variable: "$metrics['top_contributors']['users']", description: 'Top contributors list (post_count)' },
          { variable: "$metrics['most_loved']['users']", description: 'Most loved members list (like_count)' },
          { variable: "$metrics['best_answers_leaderboard']['users']", description: 'Best answers list (answer_count)' },
          { variable: "$metrics['badge_leaderboard']['users']", description: 'Badge leaderboard list (badge_count)' },
          ...extraFor('community'),
        ],
      },
    ];

    const builtInKeys = new Set(builtInCards.map((card) => card.key));
    const customCards: VariableGroupCard[] = this.customVariables
      .filter((group) => !builtInKeys.has(group.key) && group.variables.length > 0)
      .map((group) => ({
        key: group.key,
        title:
          group.title !== null && group.title !== ''
            ? group.title
            : group.key === 'extensions'
              ? app.translator.trans('huseyinfiliz-rewind.admin.templates.var_group_extensions')
              : group.key,
        icon: group.icon || 'fas fa-puzzle-piece',
        variables: group.variables.map((item) => ({
          variable: item.variable,
          description: this.resolveVariableDescription(item),
        })),
      }));

    const cards = [...builtInCards, ...customCards];

    return (
      <div className="RewindSettings-varsGrid">
        {cards.map((card) => (
          <div className="RewindSettings-varCard" key={card.key}>
            <div className="RewindSettings-varCardTitle">
              <i className={card.icon} /> {card.title}
            </div>
            <div className="RewindSettings-varList">{card.variables.map((row) => this.renderVarRow(row.variable, row.description))}</div>
          </div>
        ))}
      </div>
    );
  }

  renderVarRow(variable: string, desc: string): Mithril.Children {
    return (
      <div className="RewindSettings-varRow" key={variable} onclick={() => this.copyToClipboard(`{{ ${variable} }}`)}>
        <code className="RewindSettings-varCode">{variable}</code>
        <span className="RewindSettings-varDesc">{desc}</span>
        <i
          className="fas fa-copy RewindSettings-varCopy"
          title={extractText(app.translator.trans('huseyinfiliz-rewind.admin.templates.copy_blade_tag'))}
        />
      </div>
    );
  }

  copyToClipboard(text: string) {
    if (navigator.clipboard) {
      navigator.clipboard.writeText(text).then(() => {
        app.alerts.show({ type: 'success' }, app.translator.trans('huseyinfiliz-rewind.admin.templates.copied', { text }));
      });
    }
  }

  getYearModes(): Record<string, string> {
    const raw = this.setting('huseyinfiliz-rewind.year_render_modes')();
    try {
      return typeof raw === 'string' ? JSON.parse(raw || '{}') : raw || {};
    } catch {
      return {};
    }
  }

  setYearMode(year: string | number, mode: string) {
    const modes = { ...this.getYearModes() };
    if (!mode || mode === 'slideshow') {
      delete modes[String(year)];
    } else {
      modes[String(year)] = mode;
    }
    this.setting('huseyinfiliz-rewind.year_render_modes')(JSON.stringify(modes));
    m.redraw();
  }

  getAllDisplayYears(): number[] {
    const activeYear = this.activeYear();
    const set = new Set<number>([activeYear]);

    this.historicalYears.forEach((y) => {
      set.add(y);
    });

    const modes = this.getYearModes();
    Object.keys(modes).forEach((y) => {
      const parsed = parseInt(y, 10);
      if (!isNaN(parsed) && parsed >= 2000 && parsed <= 2100) {
        set.add(parsed);
      }
    });
    return Array.from(set).sort((a, b) => b - a);
  }
}

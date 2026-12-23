import HomeController from './HomeController'
import FaqController from './FaqController'
import LegalController from './LegalController'
import OpenPlay from './OpenPlay'
import PaymongoWebhookController from './PaymongoWebhookController'
import MessengerWebhookController from './MessengerWebhookController'
import ResourceBookingController from './ResourceBookingController'
import Rental from './Rental'
import NotificationController from './NotificationController'
import DashboardController from './DashboardController'
import PaymentController from './PaymentController'
import PlayerController from './PlayerController'
import ResourceController from './ResourceController'
import Pos from './Pos'
import ReportController from './ReportController'
import AnnouncementController from './AnnouncementController'
import CoachController from './CoachController'
import Admin from './Admin'
import Settings from './Settings'
import SessionController from './SessionController'

const Controllers = {
    HomeController: Object.assign(HomeController, HomeController),
    FaqController: Object.assign(FaqController, FaqController),
    LegalController: Object.assign(LegalController, LegalController),
    OpenPlay: Object.assign(OpenPlay, OpenPlay),
    PaymongoWebhookController: Object.assign(PaymongoWebhookController, PaymongoWebhookController),
    MessengerWebhookController: Object.assign(MessengerWebhookController, MessengerWebhookController),
    ResourceBookingController: Object.assign(ResourceBookingController, ResourceBookingController),
    Rental: Object.assign(Rental, Rental),
    NotificationController: Object.assign(NotificationController, NotificationController),
    DashboardController: Object.assign(DashboardController, DashboardController),
    PaymentController: Object.assign(PaymentController, PaymentController),
    PlayerController: Object.assign(PlayerController, PlayerController),
    ResourceController: Object.assign(ResourceController, ResourceController),
    Pos: Object.assign(Pos, Pos),
    ReportController: Object.assign(ReportController, ReportController),
    AnnouncementController: Object.assign(AnnouncementController, AnnouncementController),
    CoachController: Object.assign(CoachController, CoachController),
    Admin: Object.assign(Admin, Admin),
    Settings: Object.assign(Settings, Settings),
    SessionController: Object.assign(SessionController, SessionController),
}

export default Controllers